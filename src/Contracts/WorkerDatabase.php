<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * The database connection of a worker process.
 *
 * @internal
 */
interface WorkerDatabase
{
    /**
     * Checks that the server is safe to claim from and applies the worker's
     * session settings. Cheap to call again.
     *
     * @return string the engine and version, for example "pgsql 180000"
     *
     * @throws UnsupportedDatabase
     */
    public function prepare(TenantContext $tenant): string;

    public function reconnect(TenantContext $tenant): void;

    /** Releases the connection while idle. The next query opens it again. */
    public function disconnect(TenantContext $tenant): void;

    /** True when the exception means the database connection is gone. */
    public function lostConnection(\Throwable $e): bool;
}
