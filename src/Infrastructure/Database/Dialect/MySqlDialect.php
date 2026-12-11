<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect;

final class MySqlDialect implements SqlDialect
{
    public function dbNow(): string
    {
        // Never NOW(): it follows the session time zone.
        return 'UTC_TIMESTAMP(6)';
    }

    public function addSeconds(string $expression): string
    {
        return "({$expression} + INTERVAL ? SECOND)";
    }

    public function isolationStatement(): string
    {
        // No SESSION keyword: affects the next transaction only.
        return 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';
    }

    public function isolationPrecedesBegin(): bool
    {
        return true;
    }

    public function lockTimeoutStatements(int $lockTimeoutSeconds, ?int $statementTimeoutSeconds): array
    {
        // MySQL has only session-level lock timeouts, which must not leak into
        // host connections. Worker processes set them on their own connection.
        return [];
    }

    /**
     * ON DUPLICATE KEY, never INSERT IGNORE, which hides unrelated errors.
     * MySQL applies it to every unique key, so $conflictColumns only picks the
     * no-op assignment.
     */
    public function upsertIgnore(string $table, array $columns, array $conflictColumns, ?string $conflictPredicate = null): string
    {
        $noop = $columns[0];

        return $this->insert($table, $columns)." ON DUPLICATE KEY UPDATE {$noop} = {$noop}";
    }

    public function upsertIncrement(string $table, array $columns, array $conflictColumns, string $counterColumn, array $touchColumns = []): string
    {
        $updates = ["{$counterColumn} = {$counterColumn} + 1"];

        foreach ($touchColumns as $column) {
            $updates[] = "{$column} = {$this->dbNow()}";
        }

        return $this->insert($table, $columns).' ON DUPLICATE KEY UPDATE '.implode(', ', $updates);
    }

    /**
     * @param  non-empty-list<string>  $columns
     */
    private function insert(string $table, array $columns): string
    {
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));

        return "INSERT INTO {$table} (".implode(', ', $columns).") VALUES ({$placeholders})";
    }
}
