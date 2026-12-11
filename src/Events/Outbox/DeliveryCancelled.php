<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/** Dispatched after a delivery is cancelled and will never be sent. */
final readonly class DeliveryCancelled
{
    public ?string $correlationId;

    public ?string $workerId;

    /**
     * @param  string  $reason  why it was cancelled, for example "endpoint_archived"
     */
    public function __construct(
        public string $tenantId,
        public \DateTimeImmutable $occurredAt,
        public string $messageId,
        public string $deliveryId,
        public string $endpointId,
        public string $reason,
        public string $actor,
    ) {
        $this->correlationId = null;
        $this->workerId = null;
    }
}
