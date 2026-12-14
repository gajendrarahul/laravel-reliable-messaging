<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Circuit;

/** An endpoint's circuit opened, or a probe failed and it opened again. */
final readonly class CircuitOpened
{
    public ?string $correlationId;

    public function __construct(
        public string $tenantId,
        public \DateTimeImmutable $occurredAt,
        public ?string $workerId,
        public string $endpointId,
        public int $consecutiveFailures,
        /** When the next probe may go out. */
        public \DateTimeImmutable $nextProbeAt,
    ) {
        $this->correlationId = null;
    }
}
