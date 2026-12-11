<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/**
 * Recovery took back a delivery whose worker did not finish in time.
 */
final readonly class DeliveryLeaseExpired
{
    public ?string $correlationId;

    /**
     * @param  bool  $attemptStarted  true when the delivery may already have been sent
     * @param  string|null  $workerId  the worker that ran the recovery; null for the command
     */
    public function __construct(
        public string $tenantId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $messageId,
        public string $deliveryId,
        public string $endpointId,
        public int $attempt,
        public bool $attemptStarted,
        public string $previousWorkerId,
    ) {
        $this->correlationId = null;
    }
}
