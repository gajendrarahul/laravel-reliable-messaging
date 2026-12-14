<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Circuit;

/** A change of state, with what the events about it need to say. */
final readonly class CircuitChange
{
    public function __construct(
        public CircuitTransition $transition,
        public int $consecutiveFailures,
        /** When the next probe may go out; set when the circuit opened. */
        public ?\DateTimeImmutable $nextProbeAt = null,
        /** How long the circuit was open; set when it closed. */
        public ?int $openSeconds = null,
    ) {}
}
