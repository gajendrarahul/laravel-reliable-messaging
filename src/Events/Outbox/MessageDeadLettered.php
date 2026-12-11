<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/** Every delivery of a message has ended, and at least one was dead-lettered. */
final readonly class MessageDeadLettered
{
    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $messageId,
        public int $deadDeliveries,
    ) {}
}
