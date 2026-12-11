<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;

final class FrozenClock implements Clock
{
    private int $nanos = 0;

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));
    }

    public function monotonicNanos(): int
    {
        return $this->nanos;
    }

    public function advance(int $seconds): void
    {
        $this->nanos += $seconds * 1_000_000_000;
    }
}
