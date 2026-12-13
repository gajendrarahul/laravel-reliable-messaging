<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantActivation;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Contracts\WorkerDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;

/** Runs lease recovery once over every database a request covers: for deliveries, or for inbox messages. */
final class RecoveryRunner
{
    public function __construct(
        private readonly TenancyMode $mode,
        private readonly string $connectionName,
        private readonly TenantDatabaseManager $manager,
        private readonly TenantConnectionResolver $tenantConnections,
        private readonly TenantActivation $activation,
        private readonly WorkerDatabase $database,
        /** @var \Closure(TenantContext, RecoveryRequest): RecoveryCounts */
        private readonly \Closure $recover,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return array{RecoveryCounts, array<string, string>} what was done, and tenant => error class for tenants that failed
     */
    public function run(RecoveryRequest $request): array
    {
        if ($this->mode !== TenancyMode::Separate) {
            $scope = new TenantContext(TenantContext::DEFAULT_TENANT, $this->connectionName);
            $this->database->prepare($scope);

            return [($this->recover)($scope, $request), []];
        }

        $counts = new RecoveryCounts;
        $failed = [];
        // The tenant is chosen by its database here, so no row filter is needed.
        $perTenant = new RecoveryRequest($request->limit, null, [], $request->workerId, $request->actor, $request->dryRun);

        foreach ($this->manager->tenants() as $tenantId) {
            if (($request->tenants !== null && ! in_array($tenantId, $request->tenants, true))
                || in_array($tenantId, $request->excludeTenants, true)
            ) {
                continue;
            }

            try {
                $tenant = new TenantContext($tenantId, $this->tenantConnections->connectionFor($tenantId));
                $counts->merge($this->activation->run($tenant, function (TenantContext $t) use ($perTenant): RecoveryCounts {
                    $this->database->prepare($t);

                    return ($this->recover)($t, $perTenant);
                }));
            } catch (\Throwable $e) {
                $failed[$tenantId] = $e::class;
                $this->logger->error('messaging.tenant.skipped', ['tenant_id' => $tenantId, 'exception' => $e::class]);
            }
        }

        return [$counts, $failed];
    }
}
