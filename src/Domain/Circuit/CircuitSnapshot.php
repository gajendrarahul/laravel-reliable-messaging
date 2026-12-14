<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Circuit;

/** One row of `outbox_circuit_breakers`, without the identifiers. */
final readonly class CircuitSnapshot
{
    public function __construct(
        public CircuitState $state = CircuitState::Closed,
        public int $consecutiveFailures = 0,
        public int $consecutiveTrips = 0,
        public ?\DateTimeImmutable $openedAt = null,
        public ?\DateTimeImmutable $nextProbeAt = null,
        public ?string $probeToken = null,
        public ?\DateTimeImmutable $probeExpiresAt = null,
        public ?\DateTimeImmutable $lastFailureAt = null,
        public ?\DateTimeImmutable $lastSuccessAt = null,
    ) {}
}
