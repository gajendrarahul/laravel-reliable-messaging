<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Outbox;

/** A delivery has been given up on. It stays until someone replays or discards it. */
final readonly class DeliveryDeadLettered
{
    /**
     * @param  string  $reasonCode  why no more attempts: "attempts_exhausted", "not_retryable",
     *                              "deferral_expired" (held back too long, no attempt made),
     *                              or a reason your own retry policy gave
     * @param  int  $attempts  how many attempts were made
     * @param  string|null  $workerId  the worker that saw the failure, or that recovered the lease
     * @param  string|null  $failureClass  why it was given up on, usually how the last attempt failed: transient, permanent, security or configuration
     */
    public function __construct(
        public string $tenantId,
        public ?string $correlationId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $messageId,
        public string $deliveryId,
        public string $endpointId,
        public string $reasonCode,
        public int $attempts,
        public ?string $failureClass = null,
    ) {}
}
