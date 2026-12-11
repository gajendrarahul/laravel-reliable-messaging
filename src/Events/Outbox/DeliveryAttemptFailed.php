<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/**
 * An attempt failed, and that has been stored. The delivery is either waiting to
 * be tried again or has been dead-lettered.
 */
final readonly class DeliveryAttemptFailed
{
    /**
     * @param  string  $failureClass  transient, permanent, security or configuration
     * @param  string  $failureCode  see docs/reliability/failure-handling.md
     * @param  int|null  $httpStatus  null when no response arrived
     * @param  int|null  $durationMs  null when nothing was sent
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
        public string $failureClass,
        public string $failureCode,
        public ?int $httpStatus,
        public ?int $durationMs,
    ) {}
}
