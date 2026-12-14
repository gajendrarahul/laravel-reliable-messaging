<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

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
use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Contracts\RedisPing;
use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\DatabaseFacts;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthReport;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthThresholds;
use Gajendrarahul\ReliableMessaging\Domain\Observability\TenantHealth;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\SecretDecryptionFailed;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\FakeHealthProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HealthCheckUnitTest extends TestCase
{
    private FakeHealthProbe $probe;

    protected function setUp(): void
    {
        $this->probe = new FakeHealthProbe;
    }

    private function target(?DatabaseFacts $facts = null): HealthTarget
    {
        $facts ??= $this->probe->facts(new TenantContext('default', 'lrm'));

        return new HealthTarget(new TenantContext('default', 'lrm'), null, static fn (): DatabaseFacts => $facts);
    }

    /**
     * @param  list<string>  $tables
     * @param  list<string>  $indexes
     */
    private function facts(?string $problem = null, bool $certified = true, bool $readOnly = false, array $tables = [], array $indexes = [], float $skew = 0.1): DatabaseFacts
    {
        return new DatabaseFacts('pgsql', '18.1', $problem, $certified, [], $readOnly, $tables, $indexes, $skew);
    }

    public function test_statuses_rank_and_map_to_the_monitoring_exit_codes(): void
    {
        self::assertSame([0, 0, 1, 2, 3], array_map(static fn (HealthStatus $s): int => $s->exitCode(), [HealthStatus::Ok, HealthStatus::Info, HealthStatus::Warning, HealthStatus::Critical, HealthStatus::Unknown]));
        self::assertSame(HealthStatus::Critical, HealthStatus::worst([HealthStatus::Warning, HealthStatus::Critical, HealthStatus::Unknown]));
        self::assertSame(HealthStatus::Unknown, HealthStatus::worst([HealthStatus::Warning, HealthStatus::Unknown, HealthStatus::Ok]));
        self::assertSame(HealthStatus::Warning, HealthStatus::worst([HealthStatus::Info, HealthStatus::Warning]));
        self::assertSame(HealthStatus::Ok, HealthStatus::worst([HealthStatus::Info]));
        self::assertSame(HealthStatus::Ok, HealthStatus::worst([]));
    }

    public function test_the_report_has_the_documented_json_shape(): void
    {
        $report = new HealthReport(new \DateTimeImmutable('2026-12-11 10:00:00', new \DateTimeZone('UTC')), [
            'acme' => new TenantHealth('acme', [
                new CheckResult('outbox.backlog_age', HealthStatus::Warning, 412, 300, 'seconds'),
                new CheckResult('database.capabilities', HealthStatus::Ok, detail: 'mysql 8.4.3, binlog ROW'),
            ]),
        ]);

        self::assertSame([
            'status' => 'WARNING',
            'checked_at' => '2026-12-11T10:00:00Z',
            'tenants' => ['acme' => ['status' => 'WARNING', 'checks' => [
                ['id' => 'outbox.backlog_age', 'status' => 'WARNING', 'value' => 412, 'threshold' => 300, 'unit' => 'seconds'],
                ['id' => 'database.capabilities', 'status' => 'OK', 'detail' => 'mysql 8.4.3, binlog ROW'],
            ]]],
        ], $report->toArray());
    }

    public function test_the_database_answering_is_ok_and_not_answering_is_critical_without_the_message(): void
    {
        $check = new DatabaseReachableCheck($this->probe);
        self::assertSame(HealthStatus::Ok, $check->run($this->target())->status);

        $this->probe->pingFails = new \RuntimeException('SQLSTATE[08006] password=hunter2 host=10.0.0.5');
        $result = $check->run($this->target());

        self::assertSame(HealthStatus::Critical, $result->status);
        self::assertSame('the database did not answer (RuntimeException)', $result->detail);
        self::assertStringNotContainsString('hunter2', json_encode($result->toArray(), JSON_THROW_ON_ERROR));
    }

    public function test_capabilities_certification_writability_and_migrations(): void
    {
        self::assertSame(HealthStatus::Ok, (new DatabaseCapabilitiesCheck)->run($this->target($this->facts()))->status);
        $bad = (new DatabaseCapabilitiesCheck)->run($this->target($this->facts(problem: 'binlog_format must be ROW, found "MIXED".')));
        self::assertSame(HealthStatus::Critical, $bad->status);
        self::assertSame('binlog_format must be ROW, found "MIXED".', $bad->detail);

        self::assertSame(HealthStatus::Ok, (new DatabaseCertifiedCheck)->run($this->target($this->facts()))->status);
        self::assertSame(HealthStatus::Warning, (new DatabaseCertifiedCheck)->run($this->target($this->facts(certified: false)))->status);
        self::assertSame(HealthStatus::Ok, (new DatabaseCertifiedCheck)->run($this->target($this->facts(problem: 'refused', certified: false)))->status, 'a refused server has its own check');

        self::assertSame(HealthStatus::Ok, (new DatabaseWritableCheck)->run($this->target($this->facts()))->status);
        self::assertSame(HealthStatus::Critical, (new DatabaseWritableCheck)->run($this->target($this->facts(readOnly: true)))->status);

        self::assertSame(HealthStatus::Ok, (new DatabaseMigrationsCheck)->run($this->target($this->facts()))->status);
        $missing = (new DatabaseMigrationsCheck)->run($this->target($this->facts(tables: ['outbox_attempts'])));
        self::assertSame(HealthStatus::Critical, $missing->status);
        self::assertStringContainsString('outbox_attempts', (string) $missing->detail);
        $index = (new DatabaseMigrationsCheck)->run($this->target($this->facts(indexes: ['ix_outbox_claim'])));
        self::assertSame(HealthStatus::Critical, $index->status);
    }

    public function test_clock_skew_warns_beyond_thirty_seconds(): void
    {
        self::assertSame(HealthStatus::Ok, (new ClockSkewCheck)->run($this->target($this->facts(skew: 30.0)))->status);
        $result = (new ClockSkewCheck)->run($this->target($this->facts(skew: 31.4)));
        self::assertSame(HealthStatus::Warning, $result->status);
        self::assertSame(31.4, $result->value);
    }

    /**
     * @return array<string, array{?int, HealthStatus}>
     */
    public static function backlogs(): array
    {
        return [
            'nothing due' => [null, HealthStatus::Ok],
            'at the limit' => [300, HealthStatus::Ok],
            'over the limit' => [301, HealthStatus::Warning],
            'at twice the limit' => [600, HealthStatus::Warning],
            'over twice the limit' => [601, HealthStatus::Critical],
        ];
    }

    #[DataProvider('backlogs')]
    public function test_the_backlog_age_is_warning_over_the_limit_and_critical_over_twice_it(?int $age, HealthStatus $expected): void
    {
        $this->probe->oldestPending = $age;
        $thresholds = new HealthThresholds(maxBacklogAgeSeconds: 300);

        foreach ([HealthProbe::OUTBOX, HealthProbe::INBOX] as $direction) {
            $check = new BacklogAgeCheck($this->probe, $thresholds, $direction);
            self::assertSame("{$direction}.backlog_age", $check->id());
            self::assertSame($expected, $check->run($this->target())->status);
        }
    }

    public function test_expired_leases_use_five_recovery_intervals_as_their_grace(): void
    {
        $check = new ExpiredLeasesCheck($this->probe, new HealthThresholds(recoveryIntervalSeconds: 20), HealthProbe::OUTBOX);
        self::assertSame(HealthStatus::Ok, $check->run($this->target())->status);

        $this->probe->expired = 3;
        $result = $check->run($this->target());

        self::assertSame(HealthStatus::Warning, $result->status);
        self::assertSame(3, $result->value);
        self::assertContains('expiredLeases outbox grace=100', $this->probe->asked);
    }

    public function test_dead_letters_and_open_circuits_count_only_one_past_the_limit(): void
    {
        $this->probe->dead = 5000;
        $this->probe->circuits = 400;
        $thresholds = new HealthThresholds(maxDeadLetters: 3, maxOpenCircuits: 2);

        $dead = (new DeadLettersCheck($this->probe, $thresholds, HealthProbe::INBOX))->run($this->target());
        $circuits = (new OpenCircuitsCheck($this->probe, $thresholds))->run($this->target());

        self::assertSame([HealthStatus::Warning, 4], [$dead->status, $dead->value]);
        self::assertSame([HealthStatus::Warning, 3], [$circuits->status, $circuits->value]);
        self::assertContains('deadLetters inbox limit=4', $this->probe->asked);
        self::assertContains('openCircuits limit=3', $this->probe->asked);

        $this->probe->dead = 3;
        self::assertSame(HealthStatus::Ok, (new DeadLettersCheck($this->probe, $thresholds, HealthProbe::OUTBOX))->run($this->target())->status);
    }

    public function test_a_long_deferral_is_only_informational(): void
    {
        $check = new DeferredAgeCheck($this->probe, new HealthThresholds(deferredAfterSeconds: 3600));
        self::assertSame(HealthStatus::Ok, $check->run($this->target())->status);

        $this->probe->deferredAge = 7200;
        self::assertSame(HealthStatus::Info, $check->run($this->target())->status);
    }

    public function test_secrets_that_cannot_be_decrypted_are_critical_and_say_how_many_but_not_which(): void
    {
        $cipher = new class implements SecretCipher
        {
            public function encrypt(SigningSecret $secret): string
            {
                return 'enc:'.$secret->reveal();
            }

            public function decrypt(string $ciphertext): SigningSecret
            {
                if (! str_starts_with($ciphertext, 'enc:')) {
                    throw new SecretDecryptionFailed;
                }

                return new SigningSecret(substr($ciphertext, 4));
            }
        };
        $check = new SecretsDecryptableCheck($this->probe, $cipher, new HealthThresholds);

        self::assertSame(HealthStatus::Ok, $check->run($this->target())->status, 'no endpoints is fine');

        $this->probe->secrets = ['enc:whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=', 'garbage-SECRET', 'garbage-two'];
        $result = $check->run($this->target());

        self::assertSame(HealthStatus::Critical, $result->status);
        self::assertSame(2, $result->value);
        self::assertStringNotContainsString('garbage', json_encode($result->toArray(), JSON_THROW_ON_ERROR));
    }

    public function test_redis_trouble_is_never_more_than_a_warning(): void
    {
        $down = new class implements RedisPing
        {
            public function ping(int $timeoutSeconds): bool
            {
                return false;
            }
        };
        $throws = new class implements RedisPing
        {
            public function ping(int $timeoutSeconds): bool
            {
                throw new \RuntimeException('connection refused');
            }
        };
        $up = new class implements RedisPing
        {
            public function ping(int $timeoutSeconds): bool
            {
                return true;
            }
        };

        self::assertSame(HealthStatus::Warning, (new RedisReachableCheck($down))->run($this->target())->status);
        self::assertSame(HealthStatus::Warning, (new RedisReachableCheck($throws))->run($this->target())->status);
        self::assertSame(HealthStatus::Ok, (new RedisReachableCheck($up))->run($this->target())->status);
    }

    public function test_a_setting_check_reports_the_choice_when_it_is_made(): void
    {
        $on = new SettingCheck('security.proxy', true, HealthStatus::Warning, 'a proxy is set');
        $off = new SettingCheck('security.proxy', false, HealthStatus::Warning, 'a proxy is set');

        self::assertSame([HealthStatus::Warning, 'a proxy is set'], [$on->run($this->target())->status, $on->run($this->target())->detail]);
        self::assertSame(HealthStatus::Ok, $off->run($this->target())->status);
    }

    public function test_every_check_has_a_stable_documented_id(): void
    {
        $document = (string) file_get_contents(__DIR__.'/../../docs/observability/health-checks.md');
        /** @var list<HealthCheck> $checks */
        $checks = [
            new DatabaseReachableCheck($this->probe), new DatabaseCapabilitiesCheck, new DatabaseCertifiedCheck, new DatabaseWritableCheck,
            new DatabaseMigrationsCheck, new ClockSkewCheck, new DeferredAgeCheck($this->probe, new HealthThresholds), new OpenCircuitsCheck($this->probe, new HealthThresholds),
            new BacklogAgeCheck($this->probe, new HealthThresholds, HealthProbe::OUTBOX), new ExpiredLeasesCheck($this->probe, new HealthThresholds, HealthProbe::OUTBOX),
            new DeadLettersCheck($this->probe, new HealthThresholds, HealthProbe::OUTBOX),
            new RedisReachableCheck(new class implements RedisPing
            {
                public function ping(int $timeoutSeconds): bool
                {
                    return true;
                }
            }),
        ];

        foreach ($checks as $check) {
            self::assertStringContainsString('`'.$check->id().'`', $document, $check->id());
        }
    }
}
