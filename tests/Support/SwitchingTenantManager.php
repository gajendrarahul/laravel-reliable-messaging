<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;

/**
 * A host-style manager: one dynamic "tenant" connection, re-pointed per tenant.
 */
final class SwitchingTenantManager implements TenantDatabaseManager
{
    /** @var list<string> */
    public array $calls = [];

    /** @var array<string, string> tenant id => wrong database, to simulate a mis-pointed connection */
    public array $misdirect = [];

    public function __construct(
        private readonly Repository $config,
        private readonly DatabaseManager $database,
    ) {}

    public function tenants(): iterable
    {
        return ['a', 'b'];
    }

    public function activate(TenantContext $tenant): void
    {
        $this->calls[] = 'activate '.$tenant->tenantId;
        $this->config->set(
            'database.connections.tenant.database',
            $this->misdirect[$tenant->tenantId] ?? 'lrm_tenant_'.$tenant->tenantId,
        );
        $this->database->purge('tenant');
    }

    public function deactivate(TenantContext $tenant): void
    {
        $this->calls[] = 'deactivate '.$tenant->tenantId;
    }

    public function migrate(TenantContext $tenant): void {}

    public function expectedDatabaseName(TenantContext $tenant): string
    {
        return 'lrm_tenant_'.$tenant->tenantId;
    }
}
