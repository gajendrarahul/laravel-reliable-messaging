<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Retry;

use Gajendrarahul\ReliableMessaging\Contracts\RandomSource;
use Gajendrarahul\ReliableMessaging\Contracts\RetryPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryContext;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryDecision;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/**
 * Exponential backoff with full jitter (docs/reliability/retry-policy.md): the
 * wait is picked at random between nothing and a ceiling that grows with every
 * attempt, so deliveries that failed together do not come back together.
 */
final class ExponentialJitterRetryPolicy implements RetryPolicy
{
    /**
     * @param  int  $retryAfterMaxSeconds  the longest a receiver's Retry-After can make us wait
     */
    public function __construct(
        private readonly RandomSource $random,
        private readonly int $initialDelaySeconds,
        private readonly float $multiplier,
        private readonly int $maxDelaySeconds,
        private readonly bool $honorRetryAfter,
        private readonly int $retryAfterMaxSeconds,
    ) {}

    public function decide(RetryContext $context): RetryDecision
    {
        if ($context->failureClass !== FailureClass::Transient) {
            return RetryDecision::deadLetter(BoundedRetryPolicy::NOT_RETRYABLE);
        }

        if ($context->attemptNumber >= $context->maxAttempts) {
            return RetryDecision::deadLetter(BoundedRetryPolicy::ATTEMPTS_EXHAUSTED);
        }

        $delay = $this->random->integer(0, $this->ceiling($context->attemptNumber));

        // A receiver can ask us to wait longer, never to come back sooner.
        if ($this->honorRetryAfter && $context->retryAfterSeconds !== null) {
            $delay = max($delay, min($context->retryAfterSeconds, $this->retryAfterMaxSeconds));
        }

        // Never zero, or one row could be retried in a tight loop.
        return RetryDecision::retry(max(1, $delay));
    }

    /** The longest wait after the given attempt. */
    public function ceiling(int $attemptNumber): int
    {
        // In floating point, where a large power becomes a large number instead of overflowing.
        $grown = $this->initialDelaySeconds * $this->multiplier ** max(0, $attemptNumber - 1);

        return $grown >= $this->maxDelaySeconds ? $this->maxDelaySeconds : (int) $grown;
    }
}
