<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Observability;

use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Psr\Log\LoggerInterface;

/** Writes each metric as a DEBUG log line, for trying things out. */
final class LogMetricsRecorder implements MetricsRecorder
{
    public function __construct(private readonly LoggerInterface $logger) {}

    public function increment(string $name, array $labels = [], float $by = 1): void
    {
        $this->logger->debug('messaging.metric', ['metric' => $name, 'type' => 'counter', 'value' => $by, 'labels' => $labels]);
    }

    public function gauge(string $name, float $value, array $labels = []): void
    {
        $this->logger->debug('messaging.metric', ['metric' => $name, 'type' => 'gauge', 'value' => $value, 'labels' => $labels]);
    }

    public function observe(string $name, float $value, array $labels = []): void
    {
        $this->logger->debug('messaging.metric', ['metric' => $name, 'type' => 'histogram', 'value' => $value, 'labels' => $labels]);
    }
}
