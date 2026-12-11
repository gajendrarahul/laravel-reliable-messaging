<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** One tenant, nothing to switch. */
final class NullTenantDatabaseManager implements TenantDatabaseManager
{
    public function tenants(): iterable
    {
        return [TenantContext::DEFAULT_TENANT];
    }

    public function activate(TenantContext $tenant): void {}

    public function deactivate(TenantContext $tenant): void {}

    public function migrate(TenantContext $tenant): void
    {
        throw InvalidConfiguration::forKey(
            'tenancy.resolvers.manager',
            'per-tenant migration needs a TenantDatabaseManager. Without one, run "php artisan migrate".',
        );
    }

    public function expectedDatabaseName(TenantContext $tenant): ?string
    {
        return null;
    }
}
