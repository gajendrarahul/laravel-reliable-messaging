<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\OutboxableEvent;

final class SampleEvent implements OutboxableEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $eventType = 'order.placed',
        public int $schemaVersion = 1,
        public string $aggregateType = 'order',
        public string $aggregateId = '42',
        public array $payload = ['id' => 42],
        public ?string $idempotencyKey = null,
        public ?\DateTimeImmutable $occurredAt = null,
    ) {}

    public function eventType(): string
    {
        return $this->eventType;
    }

    public function schemaVersion(): int
    {
        return $this->schemaVersion;
    }

    public function aggregateType(): string
    {
        return $this->aggregateType;
    }

    public function aggregateId(): string
    {
        return $this->aggregateId;
    }

    public function payload(): array
    {
        return $this->payload;
    }

    public function idempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    public function occurredAt(): ?\DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
