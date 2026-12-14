<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Observability;

/** The limits the operator chose for `messaging:health`. */
final readonly class HealthThresholds
{
    public function __construct(
        /** The oldest eligible pending item may be this old before WARNING; at twice this, CRITICAL. */
        public int $maxBacklogAgeSeconds = 300,
        /** WARNING when the dead letters are more than this. */
        public int $maxDeadLetters = 0,
        /** WARNING when the circuits that are not closed are more than this. */
        public int $maxOpenCircuits = 0,
        /** An in-flight lease expired for longer than five times this means no recovery is running. */
        public int $recoveryIntervalSeconds = 30,
        /** A tenant that takes longer than this is UNKNOWN. */
        public int $tenantTimeoutSeconds = 5,
        /** Deferred longer than this, a delivery is reported. */
        public int $deferredAfterSeconds = 3600,
    ) {}
}
