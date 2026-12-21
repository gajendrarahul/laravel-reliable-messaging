<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Database\MySqlConnection;

/**
 * S3 (docs/product/success-criteria.md): a trigger that refuses any UPDATE or DELETE of an attempt
 * table, so a code path that rewrites history fails the test that took it. Pruning is the one
 * path allowed to delete, and it runs with the triggers removed.
 *
 * MySQL only lets an account with SUPER create a trigger while the binary log is on, so the
 * statements go through the container's root account. The triggers apply to every account.
 */
final class AppendOnlyTables
{
    /**
     * @param  list<string>  $tables  fixed table names
     */
    public static function install(Connection $db, string $server, array $tables): void
    {
        $postgres = $db->getDriverName() === 'pgsql';
        $admin = self::admin($db, $server);

        if ($postgres) {
            $admin->unprepared("CREATE OR REPLACE FUNCTION lrm_test_append_only() RETURNS trigger AS \$\$ BEGIN RAISE EXCEPTION 'lrm_test: % of % is not allowed', TG_OP, TG_TABLE_NAME; END \$\$ LANGUAGE plpgsql");
        }

        foreach ($tables as $table) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                $name = 'lrm_test_no_'.strtolower($operation).'_'.$table;
                if ($postgres) {
                    /** @var literal-string $sql */
                    $sql = "CREATE TRIGGER {$name} BEFORE {$operation} ON {$table} FOR EACH ROW EXECUTE FUNCTION lrm_test_append_only()";
                } else {
                    /** @var literal-string $sql */
                    $sql = "CREATE TRIGGER {$name} BEFORE {$operation} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'lrm_test: attempt history is append-only'";
                }

                $admin->unprepared($sql);
            }
        }
    }

    /**
     * @param  list<string>  $tables  fixed table names
     */
    public static function remove(Connection $db, string $server, array $tables): void
    {
        $postgres = $db->getDriverName() === 'pgsql';
        $admin = self::admin($db, $server);

        foreach ($tables as $table) {
            foreach (['update', 'delete'] as $operation) {
                $name = "lrm_test_no_{$operation}_{$table}";
                if ($postgres) {
                    /** @var literal-string $sql */
                    $sql = "DROP TRIGGER IF EXISTS {$name} ON {$table}";
                } else {
                    /** @var literal-string $sql */
                    $sql = "DROP TRIGGER IF EXISTS {$name}";
                }

                $admin->unprepared($sql);
            }
        }
    }

    private static function admin(Connection $db, string $server): Connection
    {
        if ($db->getDriverName() === 'pgsql') {
            return $db;
        }

        $config = TestServers::connection($server, 'lrm_test', 'root', 'root');

        return new MySqlConnection((new MySqlConnector)->connect($config), 'lrm_test');
    }
}
