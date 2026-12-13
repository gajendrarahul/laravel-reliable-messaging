<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;

final class SettableClock implements Clock
{
    public function __construct(private int $timestamp) {}

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.$this->timestamp);
    }

    public function monotonicNanos(): int
    {
        return $this->timestamp * 1_000_000_000;
    }

    public function set(int $timestamp): void
    {
        $this->timestamp = $timestamp;
    }
}
