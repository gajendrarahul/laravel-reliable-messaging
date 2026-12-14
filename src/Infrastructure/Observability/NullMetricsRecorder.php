<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Observability;

use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;

/** The default: metrics go nowhere. */
final class NullMetricsRecorder implements MetricsRecorder
{
    public function increment(string $name, array $labels = [], float $by = 1): void {}

    public function gauge(string $name, float $value, array $labels = []): void {}

    public function observe(string $name, float $value, array $labels = []): void {}
}
