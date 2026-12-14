<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Circuit;

/** The probe succeeded and the endpoint gets traffic again. */
final readonly class CircuitClosed
{
    public ?string $correlationId;

    public function __construct(
        public string $tenantId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $endpointId,
        /** How long the circuit was open, counted from the first time it opened. */
        public int $openDurationSeconds,
    ) {
        $this->correlationId = null;
    }
}
