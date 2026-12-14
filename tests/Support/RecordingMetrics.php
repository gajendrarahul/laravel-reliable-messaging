<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;

/** Keeps every metric call, for assertions. */
final class RecordingMetrics implements MetricsRecorder
{
    /** @var list<array{string, string, float, array<string, string>}> kind, name, value, labels */
    public array $calls = [];

    public function increment(string $name, array $labels = [], float $by = 1): void
    {
        $this->calls[] = ['counter', $name, $by, $labels];
    }

    public function gauge(string $name, float $value, array $labels = []): void
    {
        $this->calls[] = ['gauge', $name, $value, $labels];
    }

    public function observe(string $name, float $value, array $labels = []): void
    {
        $this->calls[] = ['histogram', $name, $value, $labels];
    }

    /**
     * @param  array<string, string>|null  $labels  null matches any labels
     * @return list<array{string, string, float, array<string, string>}>
     */
    public function of(string $name, ?array $labels = null): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call[1] === $name && ($labels === null || $call[3] === $labels),
        ));
    }

    /**
     * The sum of a counter's increments for the labels (null: any).
     *
     * @param  array<string, string>|null  $labels
     */
    public function total(string $name, ?array $labels = null): float
    {
        return array_sum(array_map(static fn (array $call): float => $call[2], $this->of($name, $labels)));
    }
}
