<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Runs transactions that LRM owns. Never used for the host's recording transaction.
 *
 * @internal
 */
interface TransactionRunner
{
    /**
     * Runs $work in a new READ COMMITTED transaction on the tenant's connection.
     * Events raised on the buffer are published after COMMIT.
     *
     * @template T
     *
     * @param  callable(EventBuffer): T  $work
     * @param  bool  $limitStatementTime  false when host code runs inside the transaction (inbox processing)
     * @return T
     *
     * @throws \LogicException when a transaction is already open on the connection
     */
    public function run(TenantContext $tenant, callable $work, bool $limitStatementTime = true): mixed;
}
