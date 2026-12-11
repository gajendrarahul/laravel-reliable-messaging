<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts\Tenancy;

use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

interface TenantDatabaseManager
{
    /**
     * @return iterable<string> tenant ids to serve; only fully migrated tenants
     */
    public function tenants(): iterable;

    public function activate(TenantContext $tenant): void;

    /** Must be idempotent and must not throw for an already inactive tenant. */
    public function deactivate(TenantContext $tenant): void;

    public function migrate(TenantContext $tenant): void;

    /** The database the tenant's connection must point at, or null to skip the identity check. */
    public function expectedDatabaseName(TenantContext $tenant): ?string;
}
