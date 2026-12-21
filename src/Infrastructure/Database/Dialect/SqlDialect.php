<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect;

use Illuminate\Database\Query\Builder;

/**
 * Engine-specific SQL fragments. Table and column names passed in must come
 * from TableNames and from constants, never from input.
 */
interface SqlDialect
{
    /**
     * The database's current UTC time with microseconds.
     *
     * @return literal-string
     */
    public function dbNow(): string;

    /**
     * The time right now, even in the middle of a long transaction.
     *
     * @return literal-string
     */
    public function clockNow(): string;

    /**
     * $expression plus a number of seconds given by ONE "?" binding.
     *
     * @param  literal-string  $expression
     * @return literal-string
     */
    public function addSeconds(string $expression): string;

    public function isolationStatement(): string;

    /** True when the isolation statement must run before BEGIN, false when right after it. */
    public function isolationPrecedesBegin(): bool;

    /**
     * Statements to run inside an LRM-owned transaction. Empty where the engine
     * has no transaction-scoped timeouts.
     *
     * @return list<string>
     */
    public function lockTimeoutStatements(int $lockTimeoutSeconds, ?int $statementTimeoutSeconds): array;

    /** A value to bind to a timestamp column, as UTC whatever the session time zone is. */
    public function timestamp(\DateTimeImmutable $time): string;

    /**
     * An INSERT with one "?" per column that does nothing on a unique conflict
     * and raises no error.
     *
     * @param  non-empty-list<string>  $columns
     * @param  non-empty-list<string>  $conflictColumns
     * @param  string|null  $conflictPredicate  the partial index predicate (PostgreSQL only)
     * @param  array<string, string>  $expressions  further columns set to an SQL expression
     */
    public function upsertIgnore(string $table, array $columns, array $conflictColumns, ?string $conflictPredicate = null, array $expressions = []): string;

    /** The clause that makes an insert return $column, or null when the engine has none. */
    public function returningClause(string $column): ?string;

    /**
     * Makes a locking read of rows picked by primary key take its locks in primary key order.
     *
     * ORDER BY alone does not: InnoDB locks rows in the order of the index it reads them through, and
     * when the optimizer reads through a secondary index and sorts afterwards, two such reads of the
     * same rows can lock them in opposite orders and deadlock. PostgreSQL locks after the sort.
     */
    public function lockInPrimaryKeyOrder(Builder $query): Builder;

    /** True when a plain SELECT may miss a row another transaction has already committed. */
    public function needsLockingReadForLatestRow(): bool;

    /**
     * An INSERT with one "?" per column that, on a unique conflict, adds one to
     * $counterColumn and sets $touchColumns to the database time.
     *
     * @param  non-empty-list<string>  $columns
     * @param  non-empty-list<string>  $conflictColumns
     * @param  list<string>  $touchColumns
     */
    public function upsertIncrement(string $table, array $columns, array $conflictColumns, string $counterColumn, array $touchColumns = []): string;
}
