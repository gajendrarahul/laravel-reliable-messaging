<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Message;

use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;

/** A validated, serialized message that has not been stored yet. */
final readonly class MessageDraft
{
    public function __construct(
        public MessageId $id,
        public string $producer,
        public EventType $eventType,
        public int $schemaVersion,
        public string $aggregateType,
        public string $aggregateId,
        public ?string $idempotencyKey,
        public string $payload,
        public string $correlationId,
        public ?string $causationId,
        public ?string $metadata,
        public \DateTimeImmutable $occurredAt,
    ) {}

    public function payloadHash(): string
    {
        return hash('sha256', $this->payload);
    }
}
