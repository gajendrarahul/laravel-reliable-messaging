<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Illuminate\Database\ConnectionResolverInterface;

/** Every tenant uses the configured LRM connection (single and shared modes). */
final class ConfigTenantConnectionResolver implements TenantConnectionResolver
{
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly ?string $connection,
    ) {}

    public function connectionFor(string $tenantId): string
    {
        return $this->connection ?? (string) $this->connections->getDefaultConnection();
    }
}
