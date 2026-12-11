<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/** Nothing is left to do for a message: every delivery arrived or was cancelled. */
final readonly class MessageCompleted
{
    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $messageId,
    ) {}
}
