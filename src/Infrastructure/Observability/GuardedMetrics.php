<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Observability;

use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricType;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Psr\Log\LoggerInterface;

/**
 * What the rest of LRM talks to. It refuses anything that is not in the
 * catalog (a metric, a label, or a label that would be unbounded) and it
 * catches whatever the real recorder throws, so metrics can never change what
 * a delivery does. The first failure of each minute is logged.
 */
final class GuardedMetrics implements MetricsRecorder
{
    private const LOG_EVERY_SECONDS = 60;

    private ?int $lastLoggedAt = null;

    /** @var array<string, array{MetricType, list<string>}> */
    private readonly array $catalog;

    public function __construct(
        private readonly MetricsRecorder $recorder,
        private readonly LoggerInterface $logger,
        private readonly Clock $clock,
        /** Whether `event_type` may be used where the catalog allows it. */
        private readonly bool $eventTypeLabel = false,
    ) {
        $this->catalog = MetricCatalog::all();
    }

    public function increment(string $name, array $labels = [], float $by = 1): void
    {
        $this->send($name, MetricType::Counter, $labels, fn (array $clean) => $this->recorder->increment($name, $clean, $by));
    }

    public function gauge(string $name, float $value, array $labels = []): void
    {
        $this->send($name, MetricType::Gauge, $labels, fn (array $clean) => $this->recorder->gauge($name, $value, $clean));
    }

    public function observe(string $name, float $value, array $labels = []): void
    {
        $this->send($name, MetricType::Histogram, $labels, fn (array $clean) => $this->recorder->observe($name, $value, $clean));
    }

    /**
     * @param  array<string, string>  $labels
     * @param  \Closure(array<string, string>): void  $emit
     */
    private function send(string $name, MetricType $type, array $labels, \Closure $emit): void
    {
        try {
            $definition = $this->catalog[$name] ?? null;

            if ($definition === null || $definition[0] !== $type) {
                $this->failed('messaging.metrics_rejected', ['metric' => $name, 'reason' => 'not in the catalog']);

                return;
            }

            $allowed = $definition[1];

            if ($this->eventTypeLabel && $name === MetricCatalog::RECORDED) {
                $allowed[] = MetricCatalog::EVENT_TYPE;
            }

            $clean = [];

            foreach ($labels as $label => $value) {
                if (! in_array($label, $allowed, true)) {
                    $this->failed('messaging.metrics_rejected', ['metric' => $name, 'label' => $label, 'reason' => 'label not allowed']);

                    return;
                }

                $clean[$label] = $value;
            }

            $emit($clean);
        } catch (\Throwable $e) {
            $this->failed('messaging.metrics_failed', ['metric' => $name, 'exception' => $e::class]);
        }
    }

    /** @param array<string, mixed> $context */
    private function failed(string $message, array $context): void
    {
        $now = intdiv($this->clock->monotonicNanos(), 1_000_000_000);

        if ($this->lastLoggedAt !== null && $now - $this->lastLoggedAt < self::LOG_EVERY_SECONDS) {
            return;
        }

        $this->lastLoggedAt = $now;

        try {
            $this->logger->warning($message, $context);
        } catch (\Throwable) {
            // A broken logger must not break delivery either.
        }
    }
}
