<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Inbox;

/** A message has been given up on. It stays until someone replays or discards it. */
final readonly class InboxMessageDeadLettered
{
    /**
     * @param  string  $reasonCode  why no more runs: "attempts_exhausted", "not_retryable", "no_processor"
     */
    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $inboxMessageId,
        public string $reasonCode,
        public int $attempts,
        public ?string $failureClass = null,
    ) {}
}
