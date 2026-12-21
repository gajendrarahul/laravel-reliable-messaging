<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect;

use Illuminate\Database\Query\Builder;

final class PostgresDialect implements SqlDialect
{
    public function dbNow(): string
    {
        return 'now()';
    }

    public function clockNow(): string
    {
        // now() is frozen at the start of the transaction.
        return 'clock_timestamp()';
    }

    public function addSeconds(string $expression): string
    {
        return "({$expression} + make_interval(secs => ?))";
    }

    public function isolationStatement(): string
    {
        return 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';
    }

    public function isolationPrecedesBegin(): bool
    {
        return false;
    }

    public function lockTimeoutStatements(int $lockTimeoutSeconds, ?int $statementTimeoutSeconds): array
    {
        $statements = [sprintf("SET LOCAL lock_timeout = '%ds'", $lockTimeoutSeconds)];

        if ($statementTimeoutSeconds !== null) {
            $statements[] = sprintf("SET LOCAL statement_timeout = '%ds'", $statementTimeoutSeconds);
        }

        return $statements;
    }

    public function timestamp(\DateTimeImmutable $time): string
    {
        // The offset stops the session time zone from reinterpreting the value.
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
    }

    public function lockInPrimaryKeyOrder(Builder $query): Builder
    {
        return $query;
    }

    public function returningClause(string $column): string
    {
        return 'RETURNING '.$column;
    }

    public function needsLockingReadForLatestRow(): bool
    {
        // Host transactions default to READ COMMITTED.
        return false;
    }

    public function upsertIgnore(string $table, array $columns, array $conflictColumns, ?string $conflictPredicate = null, array $expressions = []): string
    {
        return $this->insert($table, $columns, $expressions)
            .' ON CONFLICT ('.implode(', ', $conflictColumns).')'
            .($conflictPredicate === null ? '' : ' WHERE '.$conflictPredicate)
            .' DO NOTHING';
    }

    public function upsertIncrement(string $table, array $columns, array $conflictColumns, string $counterColumn, array $touchColumns = []): string
    {
        $updates = ["{$counterColumn} = {$table}.{$counterColumn} + 1"];

        foreach ($touchColumns as $column) {
            $updates[] = "{$column} = {$this->dbNow()}";
        }

        return $this->insert($table, $columns)
            .' ON CONFLICT ('.implode(', ', $conflictColumns).') DO UPDATE SET '.implode(', ', $updates);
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
