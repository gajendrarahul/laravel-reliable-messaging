<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Inbox;

/** There was no processor for the message, and the policy is to skip it. */
final readonly class InboxMessageSkipped
{
    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $inboxMessageId,
        public ?string $eventType,
    ) {}
}
