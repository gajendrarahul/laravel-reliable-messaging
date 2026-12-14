<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/** A delivery was put off without using an attempt. */
final readonly class DeliveryDeferred
{
    public ?string $correlationId;

    /**
     * @param  string  $reason  a `DeferReason` value: circuit_open, probe_in_progress or endpoint_disabled
     * @param  \DateTimeImmutable  $until  when it becomes eligible again, give or take clock differences
     */
    public function __construct(
        public string $tenantId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $messageId,
        public string $deliveryId,
        public string $endpointId,
        public string $reason,
        public \DateTimeImmutable $until,
    ) {
        $this->correlationId = null;
    }
}
