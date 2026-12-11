<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Operations;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantActivation;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Contracts\WorkerDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;

/**
 * Runs an operator command once for every database it covers: one database in
 * single and shared mode, each tenant's own in separate mode.
 *
 * @internal
 */
final class DatabaseScopes
{
    public function __construct(
        private readonly TenancyMode $mode,
        private readonly string $connectionName,
        private readonly TenantDatabaseManager $manager,
        private readonly TenantConnectionResolver $tenantConnections,
        private readonly TenantActivation $activation,
        private readonly WorkerDatabase $database,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * $work receives the database, and the tenants to limit itself to there
     * (null = all of them). In separate mode a tenant that fails is skipped.
     *
     * @param  list<string>|null  $tenants  null means every tenant
     * @param  callable(TenantContext, list<string>|null): void  $work
     * @return array<string, string> tenant => error class, for the tenants that failed
     */
    public function each(?array $tenants, callable $work): array
    {
        if ($this->mode !== TenancyMode::Separate) {
            $scope = new TenantContext(TenantContext::DEFAULT_TENANT, $this->connectionName);
            $this->database->prepare($scope);
            $work($scope, $tenants);

            return [];
        }

        $failed = [];

        foreach ($this->manager->tenants() as $tenantId) {
            if ($tenants !== null && ! in_array($tenantId, $tenants, true)) {
                continue;
            }

            try {
                $tenant = new TenantContext($tenantId, $this->tenantConnections->connectionFor($tenantId));
                $this->activation->run($tenant, function (TenantContext $t) use ($work): bool {
                    $this->database->prepare($t);
                    // The database is the tenant's, so no row filter is needed.
                    $work($t, null);

                    return true;
                });
            } catch (\Throwable $e) {
                $failed[$tenantId] = $e::class;
                $this->logger->error('messaging.tenant.skipped', ['tenant_id' => $tenantId, 'exception' => $e::class]);
            }
        }

        return $failed;
    }
}
