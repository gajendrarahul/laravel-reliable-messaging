<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitDecision;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitTransition;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Stops sending to an endpoint that keeps failing.
 *
 * @internal
 */
interface CircuitBreaker
{
    /** Never waits. */
    public function acquire(TenantContext $tenant, EndpointId $endpoint): CircuitDecision;

    /**
     * Runs inside the caller's transaction, after the delivery and attempt are
     * written and before the message is settled (the global lock order).
     */
    public function recordOutcome(TenantContext $tenant, EndpointId $endpoint, CircuitDecision $decision, AttemptOutcome $outcome): ?CircuitTransition;
}
