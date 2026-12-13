<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/**
 * One row of run history. The start time and the next retry time are taken from
 * the message, so they are always database time.
 */
final readonly class InboxAttemptRecord
{
    public function __construct(
        public string $inboxMessageId,
        public int $attemptNumber,
        public InboxAttemptOutcome $outcome,
        public string $workerId,
        public ?string $processor = null,
        public ?FailureClass $failureClass = null,
        public ?string $failureCode = null,
        public ?int $durationMs = null,
        /** Must already be free of secrets and payload contents. */
        public ?string $errorMessage = null,
    ) {}
}
