<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Inbox;

/** An operator put a dead letter back in the queue. */
final readonly class InboxMessageReplayed
{
    public function __construct(
        public string $tenantId,
        public \DateTimeImmutable $occurredAt,
        public string $inboxMessageId,
        public string $actor,
        public ?string $reason,
    ) {}
}
