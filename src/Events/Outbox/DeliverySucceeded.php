<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/** A receiver accepted a delivery, and that has been stored. */
final readonly class DeliverySucceeded
{
    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public string $workerId,
        public string $messageId,
        public string $deliveryId,
        public string $endpointId,
        public int $attempt,
        public int $httpStatus,
        public int $durationMs,
    ) {}
}
