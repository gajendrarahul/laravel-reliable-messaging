<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Database\MySqlConnection;

/**
 * How many deadlocks the database server has detected since it started. PostgreSQL counts them per
 * database. MySQL counts them for the server, in the InnoDB metric `lock_deadlocks`, and an account
 * needs the PROCESS privilege to read it, so the container's root account is used.
 */
final class DeadlockCounter
{
    public static function read(Connection $db, string $server): int
    {
        if ($db->getDriverName() === 'pgsql') {
            return self::integer($db->selectOne('SELECT deadlocks AS n FROM pg_stat_database WHERE datname = current_database()'));
        }

        $admin = new MySqlConnection((new MySqlConnector)->connect(TestServers::connection($server, 'lrm_test', 'root', 'root')), 'lrm_test');

        return self::integer($admin->selectOne("SELECT count AS n FROM information_schema.innodb_metrics WHERE name = 'lock_deadlocks'"));
    }

    private static function integer(mixed $row): int
    {
        $values = (array) $row;

        return is_numeric($values['n'] ?? null) ? (int) $values['n'] : throw new \RuntimeException('The server did not report its deadlock count.');
    }
}
