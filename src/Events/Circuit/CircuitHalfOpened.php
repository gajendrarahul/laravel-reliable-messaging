<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Circuit;

/** A worker took the single probe of an open circuit. */
final readonly class CircuitHalfOpened
{
    public ?string $correlationId;

    public function __construct(
        public string $tenantId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $endpointId,
    ) {
        $this->correlationId = null;
    }
}
