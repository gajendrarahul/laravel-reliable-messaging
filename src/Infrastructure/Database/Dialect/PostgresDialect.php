<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect;

final class PostgresDialect implements SqlDialect
{
    public function dbNow(): string
    {
        return 'now()';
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

    public function upsertIgnore(string $table, array $columns, array $conflictColumns, ?string $conflictPredicate = null): string
    {
        return $this->insert($table, $columns)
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
     */
    private function insert(string $table, array $columns): string
    {
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));

        return "INSERT INTO {$table} (".implode(', ', $columns).") VALUES ({$placeholders})";
    }
}
