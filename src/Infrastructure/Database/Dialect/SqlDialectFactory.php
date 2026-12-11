<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Illuminate\Database\Connection;

final class SqlDialectFactory
{
    /**
     * @throws UnsupportedDatabase for any driver other than pgsql and mysql
     */
    public function for(Connection $connection): SqlDialect
    {
        return match ($connection->getDriverName()) {
            'pgsql' => new PostgresDialect,
            'mysql' => new MySqlDialect,
            default => throw UnsupportedDatabase::driver($connection->getDriverName()),
        };
    }
}
