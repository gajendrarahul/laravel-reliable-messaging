<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionGuard;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

final class DbTransactionRunner implements TransactionRunner
{
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly SqlDialectFactory $dialects,
        private readonly EventPublisher $events,
        private readonly TransactionGuard $guard,
        private readonly int $lockTimeoutSeconds,
        private readonly int $statementTimeoutSeconds,
    ) {}

    public function run(TenantContext $tenant, callable $work, bool $limitStatementTime = true): mixed
    {
        $connection = $this->connections->connection($tenant->connectionName);

        if (! $connection instanceof Connection) {
            throw new \LogicException('LRM needs an Illuminate\\Database\\Connection.');
        }

        // Nesting would silently drop the isolation level and publish events
        // before the outer transaction commits.
        if ($connection->transactionLevel() > 0) {
            throw new \LogicException(sprintf(
                'An LRM transaction cannot start inside an open transaction on connection "%s".',
                $tenant->connectionName,
            ));
        }

        $dialect = $this->dialects->for($connection);
        $buffer = new EventBuffer;

        // MySQL: applies to the next transaction only, so the session is unchanged.
        if ($dialect->isolationPrecedesBegin()) {
            $connection->statement($dialect->isolationStatement());
        }

        $result = $connection->transaction(function () use ($connection, $dialect, $buffer, $work, $limitStatementTime) {
            if (! $dialect->isolationPrecedesBegin()) {
                $connection->statement($dialect->isolationStatement());
            }

            $timeouts = $dialect->lockTimeoutStatements(
                $this->lockTimeoutSeconds,
                $limitStatementTime ? $this->statementTimeoutSeconds : null,
            );

            foreach ($timeouts as $statement) {
                $connection->statement($statement);
            }

            return $work($buffer);
        });

        foreach ($buffer->release() as $event) {
            $this->events->publish($event);
            // None was open when this started, so an open one is a listener's.
            $this->guard->closeLeaked($tenant, $event::class);
        }

        return $result;
    }
}
