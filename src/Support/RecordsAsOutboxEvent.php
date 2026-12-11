<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Support;

/** Defaults for the optional parts of OutboxableEvent. */
trait RecordsAsOutboxEvent
{
    public function schemaVersion(): int
    {
        return 1;
    }

    public function idempotencyKey(): ?string
    {
        return null;
    }

    public function occurredAt(): ?\DateTimeImmutable
    {
        return null;
    }
}
