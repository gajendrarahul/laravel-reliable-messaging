<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Circuit;

/** What recording an outcome does to a breaker row. */
final readonly class CircuitStep
{
    public function __construct(
        public CircuitSnapshot $after,
        /** False when the row stays as it is, so nothing is written. */
        public bool $write,
        public ?CircuitChange $change = null,
    ) {}
}
