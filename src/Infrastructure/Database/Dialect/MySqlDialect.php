<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect;

use Illuminate\Database\Query\Builder;

final class MySqlDialect implements SqlDialect
{
    public function dbNow(): string
    {
        // Never NOW(): it follows the session time zone.
        return 'UTC_TIMESTAMP(6)';
    }

    public function clockNow(): string
    {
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

    public function timestamp(\DateTimeImmutable $time): string
    {
        // No offset: MySQL would convert the value into the session time zone.
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    public function lockInPrimaryKeyOrder(Builder $query): Builder
    {
        // The name of the primary key index is always PRIMARY.
        return $query->forceIndex('PRIMARY');
    }

    public function returningClause(string $column): ?string
    {
        return null;
    }

    public function needsLockingReadForLatestRow(): bool
    {
        // Under REPEATABLE READ, MySQL's default, a plain SELECT reads an older snapshot.
        return true;
    }

    /**
     * ON DUPLICATE KEY, never INSERT IGNORE, which hides unrelated errors.
     * MySQL applies it to every unique key, so $conflictColumns only picks the
     * no-op assignment.
     */
    public function upsertIgnore(string $table, array $columns, array $conflictColumns, ?string $conflictPredicate = null, array $expressions = []): string
    {
        $noop = $columns[0];

        return $this->insert($table, $columns, $expressions)." ON DUPLICATE KEY UPDATE {$noop} = {$noop}";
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
     * @param  array<string, string>  $expressions
     */
    private function insert(string $table, array $columns, array $expressions = []): string
    {
        $values = [...array_fill(0, count($columns), '?'), ...array_values($expressions)];
        $names = [...$columns, ...array_keys($expressions)];

        return "INSERT INTO {$table} (".implode(', ', $names).') VALUES ('.implode(', ', $values).')';
    }
}
