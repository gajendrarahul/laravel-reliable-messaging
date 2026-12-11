<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryContext;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryDecision;

/**
 * Decides what happens after a failed attempt. No I/O.
 *
 * It must dead-letter when attemptNumber >= maxAttempts or the failure is not
 * transient. LRM enforces both whatever the policy returns.
 */
interface RetryPolicy
{
    public function decide(RetryContext $context): RetryDecision;
}
