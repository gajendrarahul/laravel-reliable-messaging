<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Circuit;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;

/** Whether a delivery may be sent to an endpoint now. */
final readonly class CircuitDecision
{
    private function __construct(
        /** null = send; otherwise try again after this many seconds */
        public ?int $deferSeconds,
        public ?DeferReason $reason,
        /** set when this delivery is the single test request to a broken endpoint */
        public ?string $probeToken,
        /** The failure count seen when it was allowed; a success only writes if this was above zero. */
        public int $consecutiveFailures = 0,
    ) {}

    public static function allow(int $consecutiveFailures = 0): self
    {
        return new self(null, null, null, $consecutiveFailures);
    }

    public static function probe(string $token): self
    {
        return new self(null, null, $token);
    }

    public static function defer(int $seconds, DeferReason $reason): self
    {
        return new self(max(0, $seconds), $reason, null);
    }
}
