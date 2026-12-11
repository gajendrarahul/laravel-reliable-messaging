<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/** An operator put a dead letter back in the queue. */
final readonly class DeliveryReplayed
{
    public ?string $correlationId;

    /**
     * @param  int  $attemptBudget  how many further attempts it was given
     */
    public function __construct(
        public string $tenantId,
        public \DateTimeImmutable $occurredAt,
        public string $messageId,
        public string $deliveryId,
        public string $endpointId,
        public string $actor,
        public string $reason,
        public int $attemptBudget,
    ) {
        $this->correlationId = null;
    }
}
