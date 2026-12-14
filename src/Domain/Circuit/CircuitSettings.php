<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Circuit;

/** The `circuit_breaker` configuration, after validation. */
final readonly class CircuitSettings
{
    public function __construct(
        public bool $enabled,
        /** Counted failures in a row that open a closed circuit. */
        public int $failureThreshold,
        /** How long the circuit stays open the first time. */
        public int $openSeconds,
        /** The longest it ever stays open. */
        public int $maxOpenSeconds,
        /** How long the single probe may take before another worker may probe. */
        public int $probeLeaseSeconds,
    ) {}

    /** Seconds to stay open after the given number of trips in a row: 60, 120, 240, 480, then 900. */
    public function cooldownSeconds(int $trips): int
    {
        $doublings = max(0, $trips - 1);

        // Beyond 62 doublings the product would overflow, and the cap applies long before.
        if ($doublings > 30) {
            return $this->maxOpenSeconds;
        }

        return min($this->openSeconds * (2 ** $doublings), $this->maxOpenSeconds);
    }
}
