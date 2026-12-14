<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;

/** A recorder whose backend is down. */
final class ThrowingMetrics implements MetricsRecorder
{
    public function increment(string $name, array $labels = [], float $by = 1): void
    {
        throw new \RuntimeException('metrics backend down');
    }

    public function gauge(string $name, float $value, array $labels = []): void
    {
        throw new \RuntimeException('metrics backend down');
    }

    public function observe(string $name, float $value, array $labels = []): void
    {
        throw new \RuntimeException('metrics backend down');
    }
}
