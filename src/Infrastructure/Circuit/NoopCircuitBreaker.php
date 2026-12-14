<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Circuit;

use Gajendrarahul\ReliableMessaging\Contracts\CircuitBreaker;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitChange;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitDecision;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** Always allows. Used when `circuit_breaker.enabled` is false. */
final class NoopCircuitBreaker implements CircuitBreaker
{
    public function acquire(TenantContext $tenant, EndpointId $endpoint): CircuitDecision
    {
        return CircuitDecision::allow();
    }

    public function recordOutcome(TenantContext $tenant, EndpointId $endpoint, CircuitDecision $decision, AttemptOutcome $outcome, ?string $failureCode = null): ?CircuitChange
    {
        return null;
    }
}
