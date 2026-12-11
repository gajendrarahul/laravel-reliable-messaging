<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Recording;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Which connection a message is recorded on (docs/tenancy/connection-management.md):
 * an explicit name, else the tenant's own connection in separate mode, else the
 * configured LRM connection.
 */
final class RecordingConnection
{
    /**
     * @param  \Closure(): string  $configured  database.connection, or the application default
     */
    public function __construct(
        private readonly TenancyMode $mode,
        private readonly TenantContextResolver $tenants,
        private readonly \Closure $configured,
    ) {}

    public function forTenant(TenantContext $tenant, ?string $explicit = null): string
    {
        return $explicit ?? ($this->mode === TenancyMode::Separate ? $tenant->connectionName : ($this->configured)());
    }

    /** For opening a transaction. Asks for the current tenant only when it decides the answer. */
    public function current(?string $explicit = null): string
    {
        if ($explicit !== null) {
            return $explicit;
        }

        return $this->mode === TenancyMode::Separate ? $this->tenants->current()->connectionName : ($this->configured)();
    }
}
