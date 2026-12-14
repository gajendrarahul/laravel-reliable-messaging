<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability;

use Gajendrarahul\ReliableMessaging\Application\Observability\Health\BacklogAgeCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\ClockSkewCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\DatabaseCapabilitiesCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\DatabaseCertifiedCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\DatabaseMigrationsCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\DatabaseReachableCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\DatabaseWritableCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\DeadLettersCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\DeferredAgeCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\ExpiredLeasesCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\OpenCircuitsCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\RedisReachableCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\SecretsDecryptableCheck;
use Gajendrarahul\ReliableMessaging\Application\Observability\Health\SettingCheck;
use Gajendrarahul\ReliableMessaging\Application\Operations\DatabaseScopes;
use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Contracts\RedisPing;
use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\ConfigurationFacts;
use Gajendrarahul\ReliableMessaging\Domain\Observability\DatabaseFacts;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthProfile;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthReport;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthThresholds;
use Gajendrarahul\ReliableMessaging\Domain\Observability\TenantHealth;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Runs the health checks (docs/observability/health-checks.md). It never throws
 * for what it finds: a database that is down is a CRITICAL result, a check that
 * fails is UNKNOWN, and a tenant that takes too long is UNKNOWN.
 */
final class HealthChecker
{
    public function __construct(
        private readonly DatabaseScopes $scopes,
        private readonly HealthProbe $probe,
        private readonly SecretCipher $cipher,
        private readonly Clock $clock,
        private readonly ConfigurationFacts $configuration,
        private readonly ?RedisPing $redis,
    ) {}

    /**
     * @param  list<string>|null  $tenants  null means every tenant
     */
    public function run(?array $tenants, HealthProfile $profile, HealthThresholds $thresholds): HealthReport
    {
        /** @var array<string, TenantHealth> $found */
        $found = [];
        $checkedAt = $this->clock->now();

        try {
            $failed = $this->scopes->each($tenants, function (TenantContext $scope, ?array $rows) use (&$found, $profile, $thresholds): void {
                $facts = null;
                $load = function () use (&$facts, $scope): DatabaseFacts {
                    return $facts ??= $this->probe->facts($scope);
                };

                // In shared mode each tenant asked for is looked at on its own.
                foreach ($rows === null ? [null] : array_map(static fn (string $tenant): array => [$tenant], $rows) as $filter) {
                    $key = $filter === null ? $scope->tenantId : $filter[0];
                    $found[$key] = new TenantHealth($key, $this->checkTarget(new HealthTarget($scope, $filter, $load), $profile, $thresholds));
                }
            }, false);
        } catch (\Throwable $e) {
            $found[TenantContext::DEFAULT_TENANT] = new TenantHealth(TenantContext::DEFAULT_TENANT, [
                new CheckResult('database.reachable', HealthStatus::Critical, detail: 'the database did not answer ('.$e::class.')'),
            ]);
            $failed = [];
        }

        foreach ($failed as $tenant => $class) {
            $found[$tenant] = new TenantHealth($tenant, [new CheckResult('database.reachable', HealthStatus::Critical, detail: "the tenant's database could not be used ({$class})")]);
        }

        // A probe that looked at nothing has not found the system healthy: a tenant that was asked for
        // and is not there (a typo, a tenant that was removed), or no tenant at all, is UNKNOWN.
        foreach ($tenants ?? [] as $tenant) {
            $found[$tenant] ??= new TenantHealth($tenant, [new CheckResult('tenant.selected', HealthStatus::Unknown, detail: 'no such tenant was found to check')]);
        }

        if ($found === []) {
            $found[TenantContext::DEFAULT_TENANT] = new TenantHealth(TenantContext::DEFAULT_TENANT, [new CheckResult('tenant.selected', HealthStatus::Unknown, detail: 'no tenant was found to check')]);
        }

        ksort($found);

        return new HealthReport($checkedAt, $found);
    }

    /**
     * @return list<CheckResult>
     */
    private function checkTarget(HealthTarget $target, HealthProfile $profile, HealthThresholds $thresholds): array
    {
        $started = $this->clock->monotonicNanos();
        $reachable = new DatabaseReachableCheck($this->probe);
        $results = [$reachable->run($target)];

        // Nothing else can be asked of a database that does not answer.
        if ($results[0]->status === HealthStatus::Critical) {
            return $profile === HealthProfile::Full ? [...$results, ...$this->settingResults($target)] : $results;
        }

        foreach ($this->checks($profile, $thresholds) as $check) {
            if (($this->clock->monotonicNanos() - $started) / 1_000_000_000 > $thresholds->tenantTimeoutSeconds) {
                $results[] = new CheckResult('tenant.timeout', HealthStatus::Unknown, $thresholds->tenantTimeoutSeconds, null, 'seconds', 'the checks took longer than the time allowed for one tenant');

                break;
            }

            try {
                $results[] = $check->run($target);
            } catch (\Throwable $e) {
                $results[] = new CheckResult($check->id(), HealthStatus::Unknown, detail: 'the check could not run ('.$e::class.')');
            }
        }

        return $results;
    }

    /**
     * @return list<HealthCheck>
     */
    private function checks(HealthProfile $profile, HealthThresholds $thresholds): array
    {
        if ($profile === HealthProfile::Inbox) {
            return [new DatabaseWritableCheck, new DatabaseMigrationsCheck];
        }

        return [
            new DatabaseCapabilitiesCheck,
            new DatabaseCertifiedCheck,
            new DatabaseWritableCheck,
            new DatabaseMigrationsCheck,
            new ClockSkewCheck,
            new BacklogAgeCheck($this->probe, $thresholds, HealthProbe::OUTBOX),
            new ExpiredLeasesCheck($this->probe, $thresholds, HealthProbe::OUTBOX),
            new DeadLettersCheck($this->probe, $thresholds, HealthProbe::OUTBOX),
            new DeferredAgeCheck($this->probe, $thresholds),
            new OpenCircuitsCheck($this->probe, $thresholds),
            new BacklogAgeCheck($this->probe, $thresholds, HealthProbe::INBOX),
            new ExpiredLeasesCheck($this->probe, $thresholds, HealthProbe::INBOX),
            new DeadLettersCheck($this->probe, $thresholds, HealthProbe::INBOX),
            new SecretsDecryptableCheck($this->probe, $this->cipher, $thresholds),
            ...$this->settingChecks(),
            ...($this->redis === null ? [] : [new RedisReachableCheck($this->redis)]),
        ];
    }

    /**
     * @return list<HealthCheck>
     */
    private function settingChecks(): array
    {
        $configuration = $this->configuration;

        return [
            new SettingCheck('security.insecure_http', $configuration->insecureHttpAllowed, HealthStatus::Warning, 'security.allow_insecure_http is on: endpoints may use http://'),
            new SettingCheck('security.proxy', $configuration->proxyConfigured, HealthStatus::Warning, 'an outbound proxy is configured: LRM cannot check the addresses it connects to'),
            new SettingCheck('security.allowed_cidrs', $configuration->allowedCidrs > 0, HealthStatus::Info, $configuration->allowedCidrs.' address range(s) are allowed beyond the public internet'),
            new SettingCheck('circuit_breaker.disabled', ! $configuration->circuitBreakerEnabled, HealthStatus::Warning, 'the circuit breaker is off: a failing endpoint is retried at full rate'),
        ];
    }

    /**
     * @return list<CheckResult>
     */
    private function settingResults(HealthTarget $target): array
    {
        return array_map(static fn (HealthCheck $check): CheckResult => $check->run($target), $this->settingChecks());
    }
}
