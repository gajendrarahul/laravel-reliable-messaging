<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Retry;

use Gajendrarahul\ReliableMessaging\Contracts\RetryPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryContext;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryDecision;

/** The interim policy until exponential backoff: always the same wait. */
final class FixedDelayRetryPolicy implements RetryPolicy
{
    public function __construct(
        private readonly int $delaySeconds,
    ) {}

    public function decide(RetryContext $context): RetryDecision
    {
        return RetryDecision::retry($this->delaySeconds);
    }
}
