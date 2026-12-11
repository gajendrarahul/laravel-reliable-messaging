<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared;

/**
 * In-process time, used for durations and backoff. State written to the
 * database always uses database time.
 */
interface Clock
{
    public function now(): \DateTimeImmutable;

    /** Monotonic, for measuring elapsed time only. */
    public function monotonicNanos(): int;
}
