<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

/**
 * The transaction the HOST opened around its business writes. LRM only
 * observes it: it never begins, commits or rolls it back.
 *
 * @internal
 */
interface HostTransaction
{
    public function isOpen(string $connection): bool;

    /** How many transactions (savepoints included) are open on the connection. */
    public function level(string $connection): int;

    /**
     * Rolls back everything open on the connection. Only for cleaning up after a
     * processor that left a transaction open or closed one it did not open; it
     * must never be used on the host's own recording transaction.
     */
    public function rollBackAll(string $connection): void;

    /**
     * Runs $callback after the outermost transaction on THIS connection commits.
     * Discarded if that transaction, or the nested one open now, rolls back.
     */
    public function afterCommit(string $connection, \Closure $callback): void;
}
