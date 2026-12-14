<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Circuit;

/** What asking a breaker for permission does to its row, and the answer. */
final readonly class CircuitAcquisition
{
    public function __construct(
        public CircuitDecision $decision,
        public CircuitSnapshot $after,
    ) {}

    /** True when this caller won the single probe, which writes the row. */
    public function wonProbe(): bool
    {
        return $this->decision->probeToken !== null;
    }
}
