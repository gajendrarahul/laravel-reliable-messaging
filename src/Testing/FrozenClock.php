<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Testing;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;

/**
 * A clock that stands still until it is told to move, for tests of code that
 * takes a `Clock`. It does not move the database's time: to make a lease expire
 * or a retry due in a test, update `lease_expires_at` or `available_at` instead.
 *
 * Bind it yourself: `$this->app->instance(Clock::class, new FrozenClock);`
 */
final class FrozenClock implements Clock
{
    private int $nanos = 0;

    private \DateTimeImmutable $now;

    public function __construct(?\DateTimeImmutable $now = null)
    {
        $this->now = ($now ?? new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function monotonicNanos(): int
    {
        return $this->nanos;
    }

    public function advance(int $seconds): void
    {
        $this->nanos += $seconds * 1_000_000_000;
        $this->now = $this->now->modify("{$seconds} seconds");
    }
}
