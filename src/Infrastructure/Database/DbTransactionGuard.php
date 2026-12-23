<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database;

use Gajendrarahul\ReliableMessaging\Contracts\TransactionGuard;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

final class DbTransactionGuard implements TransactionGuard
{
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly LoggerInterface $logger,
    ) {}

    public function closeLeaked(TenantContext $tenant, string $after): void
    {
        $connection = $this->connections->connection($tenant->connectionName);

        // A counter in PHP: this costs no query.
        if (! $connection instanceof Connection || ($level = $connection->transactionLevel()) === 0) {
            return;
        }

        $this->logger->critical('messaging.transaction_leak', [
            'tenant_id' => $tenant->tenantId,
            'connection' => $tenant->connectionName,
            'after' => $after,
            'level' => $level,
        ]);

        try {
            $connection->rollBack(0);
        } catch (\Throwable) {
            // The server rolls back when the session ends. The next query opens a new one.
            $connection->disconnect();
        }
    }
}
