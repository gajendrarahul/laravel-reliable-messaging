<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Retry;

use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/** An attempt that just failed. */
final readonly class RetryContext
{
    /**
     * @param  int  $attemptNumber  the attempt that failed, starting at 1
     * @param  'outbound'|'inbound'  $direction
     */
    public function __construct(
        public int $attemptNumber,
        public int $maxAttempts,
        public FailureClass $failureClass,
        public ?int $retryAfterSeconds = null,
        public string $direction = 'outbound',
    ) {}
}
