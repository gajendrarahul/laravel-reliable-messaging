<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Message;

use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;

/** A stored message, as read back from the database. Times are UTC. */
final readonly class MessageRecord
{
    public function __construct(
        public MessageId $id,
        public string $tenantId,
        public string $producer,
        public string $eventType,
        public int $schemaVersion,
        public string $aggregateType,
        public string $aggregateId,
        public ?string $idempotencyKey,
        public string $payload,
        public string $payloadHash,
        public int $payloadBytes,
        public string $correlationId,
        public ?string $causationId,
        public ?string $metadata,
        public MessageStatus $status,
        public int $deliveryCount,
        public \DateTimeImmutable $occurredAt,
        public \DateTimeImmutable $recordedAt,
        public ?\DateTimeImmutable $completedAt,
    ) {}
}
