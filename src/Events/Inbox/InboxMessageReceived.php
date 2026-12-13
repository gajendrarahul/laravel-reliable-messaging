<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Inbox;

/** A verified request was stored. It is the first time this key was seen. */
final readonly class InboxMessageReceived
{
    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public string $inboxMessageId,
        public string $source,
        public ?string $eventType,
    ) {}
}
