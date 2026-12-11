<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\TenantConnectionMismatch;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\CurrentDatabaseName;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Stops a mis-pointed or stale connection from writing into another tenant's
 * database (docs/tenancy/connection-management.md).
 */
final class ConnectionIdentityCheck
{
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly CurrentDatabaseName $databaseName,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @throws TenantConnectionMismatch
     */
    public function verify(TenantContext $tenant, string $expected): void
    {
        $connection = $this->connections->connection($tenant->connectionName);

        if (! $connection instanceof Connection) {
            throw new \LogicException('LRM needs an Illuminate\\Database\\Connection.');
        }

        $actual = $this->databaseName->of($connection);

        if ($actual === $expected) {
            return;
        }

        $this->logger->critical('messaging.tenant_connection_mismatch', [
            'tenant_id' => $tenant->tenantId,
            'connection' => $tenant->connectionName,
            'expected_database' => $expected,
            'actual_database' => $actual,
        ]);

        throw TenantConnectionMismatch::between($tenant->tenantId, $tenant->connectionName, $expected, $actual);
    }
}
