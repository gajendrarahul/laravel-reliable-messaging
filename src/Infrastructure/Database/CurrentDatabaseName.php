<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Illuminate\Database\Connection;

/** Asks the server which database the connection is really using. */
final class CurrentDatabaseName
{
    public function of(Connection $connection): string
    {
        $sql = match ($connection->getDriverName()) {
            'pgsql' => 'SELECT current_database() AS name',
            'mysql' => 'SELECT DATABASE() AS name',
            default => throw UnsupportedDatabase::driver($connection->getDriverName()),
        };

        // false: ask the write connection, which is the one LRM writes through.
        $row = (array) $connection->selectOne($sql, [], false);
        $name = $row['name'] ?? null;

        return is_string($name) ? $name : '';
    }
}
