<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/** A failed delivery will be tried again. */
final readonly class DeliveryRetryScheduled
{
    /**
     * @param  int  $attempt  the attempt that failed
     * @param  \DateTimeImmutable  $nextAttemptAt  by this process's clock; the database's time decides
     * @param  string|null  $workerId  the worker that saw the failure, or that recovered the lease
     */
    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $messageId,
        public string $deliveryId,
        public string $endpointId,
        public int $attempt,
        public \DateTimeImmutable $nextAttemptAt,
        public int $delaySeconds,
    ) {}
}
