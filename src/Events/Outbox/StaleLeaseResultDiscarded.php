<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/**
 * A worker finished an attempt after losing its lease. Nothing was written: the
 * delivery already belongs to someone else.
 */
final readonly class StaleLeaseResultDiscarded
{
    /**
     * @param  string  $observedOutcome  what the worker saw, for example "delivered"
     */
    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public string $workerId,
        public string $messageId,
        public string $deliveryId,
        public string $endpointId,
        public int $attempt,
        public string $observedOutcome,
    ) {}
}
