<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database;

use Gajendrarahul\ReliableMessaging\Contracts\HostTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;

final class DbHostTransaction implements HostTransaction
{
    /**
     * @param  \Closure(): DatabaseTransactionsManager  $manager  resolved on each use, because test traits replace it
     */
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly \Closure $manager,
    ) {}

    public function isOpen(string $connection): bool
    {
        return $this->connection($connection)->transactionLevel() > 0;
    }

    public function level(string $connection): int
    {
        return $this->connection($connection)->transactionLevel();
    }

    public function rollBackAll(string $connection): void
    {
        $db = $this->connection($connection);

        if ($db->transactionLevel() > 0) {
            $db->rollBack(0);
        }
    }

    /**
     * Connection::afterCommit() is not used: it attaches the callback to the
     * most recently opened transaction on ANY connection, so it could run
     * before this one commits, or even though this one rolled back.
     */
    public function afterCommit(string $connection, \Closure $callback): void
    {
        $name = $this->connection($connection)->getName();

        $transaction = ($this->manager)()->callbackApplicableTransactions()
            ->last(static fn (DatabaseTransactionRecord $record): bool => $record->connection === $name);

        // No applicable transaction means the same as in Laravel: run now.
        if ($transaction === null) {
            $callback();

            return;
        }

        $transaction->addCallback($callback);
    }

    private function connection(string $name): Connection
    {
        $connection = $this->connections->connection($name);

        if (! $connection instanceof Connection) {
            throw new \LogicException('LRM needs an Illuminate\\Database\\Connection.');
        }

        return $connection;
    }
}
