<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Retry;

use Gajendrarahul\ReliableMessaging\Contracts\RetryPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryContext;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryDecision;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/**
 * Wraps the configured policy so that a host's own policy can never cause
 * endless retries (docs/api/contracts.md, RetryPolicy).
 */
final class BoundedRetryPolicy implements RetryPolicy
{
    public const NOT_RETRYABLE = 'not_retryable';

    public const ATTEMPTS_EXHAUSTED = 'attempts_exhausted';

    public function __construct(
        private readonly RetryPolicy $policy,
    ) {}

    public function decide(RetryContext $context): RetryDecision
    {
        if ($context->failureClass !== FailureClass::Transient) {
            return RetryDecision::deadLetter(self::NOT_RETRYABLE);
        }

        if ($context->attemptNumber >= $context->maxAttempts) {
            return RetryDecision::deadLetter(self::ATTEMPTS_EXHAUSTED);
        }

        return $this->policy->decide($context);
    }
}
