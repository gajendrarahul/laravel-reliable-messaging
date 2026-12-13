<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;

/** A run failed and its transaction was rolled back. The outcome is stored. */
final readonly class InboxProcessingFailed
{
    /**
     * @param  \DateTimeImmutable|null  $nextAttemptAt  null when no retry follows
     */
    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $inboxMessageId,
        public int $attempt,
        public FailureClass $failureClass,
        public string $failureCode,
        public ?\DateTimeImmutable $nextAttemptAt,
    ) {}
}
