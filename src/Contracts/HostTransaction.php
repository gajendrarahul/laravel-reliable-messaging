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

    /**
     * Runs $callback after the outermost transaction on THIS connection commits.
     * Discarded if that transaction, or the nested one open now, rolls back.
     */
    public function afterCommit(string $connection, \Closure $callback): void;
}
