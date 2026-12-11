<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

/**
 * A domain event the application wants delivered. Implemented by the host.
 * Invalid values are rejected by the recorder with InvalidOutboxableEvent.
 */
interface OutboxableEvent
{
    /** Lowercase dotted type such as "order.placed", at most 150 characters. */
    public function eventType(): string;

    /** At least 1. Increment on breaking payload changes. */
    public function schemaVersion(): int;

    /** Non-empty, at most 100 characters. */
    public function aggregateType(): string;

    /** Non-empty, at most 191 characters. */
    public function aggregateId(): string;

    /**
     * Scalars, arrays, null and JsonSerializable objects only.
     *
     * @return array<string, mixed>
     */
    public function payload(): array;

    /** A stable key for the SAME fact (at most 191 characters), or null for no deduplication. */
    public function idempotencyKey(): ?string;

    /** When the fact occurred, or null for the time it is recorded. */
    public function occurredAt(): ?\DateTimeImmutable;
}
