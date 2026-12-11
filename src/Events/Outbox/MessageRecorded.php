<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/**
 * Dispatched after the transaction that recorded the message commits.
 * Carries identifiers only, never the payload.
 */
final readonly class MessageRecorded
{
    public ?string $workerId;

    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public string $messageId,
        public string $eventType,
        public int $deliveryCount,
        public bool $duplicate,
    ) {
        // Recording never happens in a worker.
        $this->workerId = null;
    }
}
