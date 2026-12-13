<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Inbox;

/** A verified request had a key that was already stored. Nothing new was stored. */
final readonly class InboxDuplicateReceived
{
    /**
     * @param  bool  $payloadMatches  false when the body differs from the stored one: a sender bug, or a replay with changes
     */
    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public string $inboxMessageId,
        public string $source,
        public int $duplicateCount,
        public bool $payloadMatches,
    ) {}
}
