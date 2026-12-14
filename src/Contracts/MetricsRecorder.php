<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

/**
 * Where LRM sends its metrics. Bind your own to feed Prometheus, StatsD or
 * anything else. Implementations must not block and must not throw; LRM catches
 * what they throw all the same (docs/observability/metrics.md).
 */
interface MetricsRecorder
{
    /** @param array<string, string> $labels */
    public function increment(string $name, array $labels = [], float $by = 1): void;

    /** @param array<string, string> $labels */
    public function gauge(string $name, float $value, array $labels = []): void;

    /**
     * A histogram or summary sample.
     *
     * @param  array<string, string>  $labels
     */
    public function observe(string $name, float $value, array $labels = []): void;
}
