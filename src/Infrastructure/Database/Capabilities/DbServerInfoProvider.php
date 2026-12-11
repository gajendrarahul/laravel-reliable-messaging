<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;

/**
 * Reads server facts through the write connection, because workers must be on
 * the primary.
 */
final class DbServerInfoProvider implements ServerInfoProvider
{
    public function __construct(
        private readonly TableNames $tables,
    ) {}

    public function inspect(Connection $connection): ServerInfo
    {
        return match ($connection->getDriverName()) {
            'pgsql' => $this->postgres($connection),
            'mysql' => $this->mysql($connection),
            default => throw UnsupportedDatabase::driver($connection->getDriverName()),
        };
    }

    private function postgres(Connection $connection): ServerInfo
    {
        $row = $this->row($connection, <<<'SQL'
            SELECT current_setting('server_version_num') AS version,
                   current_setting('default_transaction_isolation') AS isolation,
                   CASE WHEN pg_is_in_recovery() THEN 1 ELSE 0 END AS in_recovery
            SQL);

        $missing = [];
        foreach ($this->claimIndexes() as $table => $index) {
            $found = $this->row($connection, <<<'SQL'
                SELECT count(*) AS found
                FROM pg_index x
                JOIN pg_class i ON i.oid = x.indexrelid
                WHERE x.indrelid = to_regclass(?) AND i.relname = ? AND x.indisvalid
                SQL, [$connection->getTablePrefix().$table, $connection->getTablePrefix().$index]);

            if (self::integer($found, 'found') === 0) {
                $missing[] = $connection->getTablePrefix().$index;
            }
        }

        return new ServerInfo(
            driver: 'pgsql',
            version: self::text($row, 'version'),
            readOnly: self::integer($row, 'in_recovery') === 1,
            defaultIsolation: self::text($row, 'isolation'),
            missingClaimIndexes: $missing,
        );
    }

    private function mysql(Connection $connection): ServerInfo
    {
        $row = $this->row($connection, <<<'SQL'
            SELECT VERSION() AS version,
                   @@log_bin AS log_bin,
                   @@binlog_format AS binlog_format,
                   @@innodb_lock_wait_timeout AS lock_wait_timeout,
                   @@global.read_only AS read_only
            SQL);

        $version = self::text($row, 'version');

        $missing = [];
        foreach ($this->claimIndexes() as $table => $index) {
            $found = $this->row($connection, <<<'SQL'
                SELECT count(*) AS found
                FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?
                SQL, [$connection->getTablePrefix().$table, $connection->getTablePrefix().$index]);

            if (self::integer($found, 'found') === 0) {
                $missing[] = $connection->getTablePrefix().$index;
            }
        }

        return new ServerInfo(
            driver: 'mysql',
            version: $version,
            // super_read_only implies read_only.
            readOnly: self::integer($row, 'read_only') === 1,
            binaryLogEnabled: self::integer($row, 'log_bin') === 1,
            binlogFormat: self::text($row, 'binlog_format'),
            lockWaitTimeout: self::integer($row, 'lock_wait_timeout'),
            missingClaimIndexes: $missing,
        );
    }

    /**
     * @return array<string, string> table => claim index
     */
    private function claimIndexes(): array
    {
        return [
            $this->tables->deliveries() => $this->tables->index('ix_deliveries_claim'),
            $this->tables->inboxMessages() => $this->tables->index('ix_inbox_claim'),
        ];
    }

    /**
     * @param  list<string>  $bindings
     * @return array<array-key, mixed>
     */
    private function row(Connection $connection, string $sql, array $bindings = []): array
    {
        return (array) $connection->selectOne($sql, $bindings, false);
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private static function integer(array $row, string $key): int
    {
        $value = $row[$key] ?? null;

        return is_numeric($value) ? (int) $value : 0;
    }
}
