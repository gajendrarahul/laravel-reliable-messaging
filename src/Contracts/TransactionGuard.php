<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Cleans up after host code, such as an event listener, that left a transaction
 * open on LRM's connection. What LRM wrote next would be inside it and be lost.
 *
 * @internal
 */
interface TransactionGuard
{
    /**
     * Rolls back and reports anything open on the tenant's connection. Only for
     * places where LRM itself has no transaction open and the host cannot have
     * a legitimate one: in a worker between writes, or after LRM's own COMMIT.
     *
     * @param  string  $after  what ran just before, for the log: an event class or a step
     */
    public function closeLeaked(TenantContext $tenant, string $after): void;
}
