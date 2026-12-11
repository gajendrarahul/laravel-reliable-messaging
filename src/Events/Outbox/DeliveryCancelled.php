<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/** Dispatched after a delivery is cancelled and will never be sent. */
final readonly class DeliveryCancelled
{
    public ?string $correlationId;

    /**
     * @param  string  $reason  why it was cancelled, for example "endpoint_archived"
     * @param  string  $actor  who or what cancelled it
     * @param  string|null  $workerId  set when a worker cancelled it at send time
     */
    public function __construct(
        public string $tenantId,
        public \DateTimeImmutable $occurredAt,
        public string $messageId,
        public string $deliveryId,
        public string $endpointId,
        public string $reason,
        public string $actor,
        public ?string $workerId = null,
    ) {
        $this->correlationId = null;
    }
}
