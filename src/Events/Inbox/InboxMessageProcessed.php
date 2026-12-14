<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Inbox;

/** A processor ran and its transaction committed with the message marked processed. */
final readonly class InboxMessageProcessed
{
    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $inboxMessageId,
        public string $processor,
        public int $attempt,
        public int $durationMs,
        public ?string $source = null,
    ) {}
}
