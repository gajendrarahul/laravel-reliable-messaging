<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database;

use Gajendrarahul\ReliableMessaging\Contracts\WorkerDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Claiming\DbClaimStrategyFactory;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\QueryException;

final class DbWorkerDatabase implements WorkerDatabase
{
    use DetectsLostConnections;

    /** @var \WeakMap<\PDO, true> sessions that already have the worker's settings */
    private \WeakMap $sessions;

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly DbClaimStrategyFactory $claims,
        private readonly int $mysqlLockWaitTimeout,
    ) {
        $this->sessions = new \WeakMap;
    }

    public function prepare(TenantContext $tenant): string
    {
        $capabilities = $this->claims->capabilities($tenant);
        $connection = $this->connection($tenant);

        // MySQL has no per-transaction lock timeout. A worker owns its session,
        // and a reconnect opens a new one that needs the setting again.
        if ($capabilities->driver === 'mysql') {
            // After an idle disconnect there is no PDO until something asks for one.
            $connection->reconnectIfMissingConnection();
            $pdo = $connection->getPdo();

            if (! isset($this->sessions[$pdo])) {
                $connection->statement('SET SESSION innodb_lock_wait_timeout = '.$this->mysqlLockWaitTimeout);
                $this->sessions[$pdo] = true;
            }
        }

        return $capabilities->driver.' '.$capabilities->version;
    }

    public function reconnect(TenantContext $tenant): void
    {
        $this->database->reconnect($tenant->connectionName);
    }

    public function disconnect(TenantContext $tenant): void
    {
        $this->database->disconnect($tenant->connectionName);
    }

    public function lostConnection(\Throwable $e): bool
    {
        // Only database errors: a transport failure can read much the same.
        if (! $e instanceof QueryException && ! $e instanceof \PDOException) {
            return false;
        }

        // 57P01: the server ended this session (shutdown, failover, pg_terminate_backend).
        return $this->causedByLostConnection($e) || (string) $e->getCode() === '57P01';
    }

    private function connection(TenantContext $tenant): Connection
    {
        $connection = $this->database->connection($tenant->connectionName);

        if (! $connection instanceof Connection) {
            throw new \LogicException('LRM needs an Illuminate\\Database\\Connection.');
        }

        return $connection;
    }
}
