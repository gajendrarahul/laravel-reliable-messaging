<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricType;
use Gajendrarahul\ReliableMessaging\Infrastructure\Observability\GuardedMetrics;
use Gajendrarahul\ReliableMessaging\Infrastructure\Observability\LogMetricsRecorder;
use Gajendrarahul\ReliableMessaging\Infrastructure\Observability\NullMetricsRecorder;
use Gajendrarahul\ReliableMessaging\Tests\Support\FrozenClock;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingLogger;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingMetrics;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class MetricLabelGuardTest extends TestCase
{
    public function test_no_metric_in_the_catalog_may_carry_a_label_with_unbounded_values(): void
    {
        foreach (MetricCatalog::all() as $name => [, $labels]) {
            self::assertSame([], array_values(array_intersect($labels, MetricCatalog::FORBIDDEN_LABELS)), "{$name} has a forbidden label");
        }
    }

    public function test_the_catalog_matches_the_documentation(): void
    {
        $document = (string) file_get_contents(__DIR__.'/../../docs/observability/metrics.md');
        preg_match_all('/^\| `(messaging_[a-z_]+)` \| (counter|gauge|histogram) \| ([^|]*) \|/m', $document, $rows, PREG_SET_ORDER);

        $documented = [];

        foreach ($rows as $row) {
            preg_match_all('/`([a-z_]+)`/', $row[3], $labels);
            $documented[$row[1]] = [$row[2], $labels[1]];
        }

        $catalog = [];

        foreach (MetricCatalog::all() as $name => [$type, $labels]) {
            $catalog[$name] = [$type->value, $labels];
        }

        ksort($documented);
        ksort($catalog);

        self::assertSame($documented, $catalog);
    }

    public function test_an_allowed_call_reaches_the_recorder(): void
    {
        [$guard, $recorder] = $this->guard();

        $guard->increment(MetricCatalog::ATTEMPTS, ['outcome' => 'delivered', 'failure_class' => 'none', 'status_class' => '2xx']);
        $guard->observe(MetricCatalog::DURATION, 0.25, ['outcome' => 'delivered']);
        $guard->gauge(MetricCatalog::CIRCUITS, 3, ['state' => 'open']);

        self::assertCount(3, $recorder->calls);
    }

    public function test_a_label_that_is_not_allowed_is_dropped_with_its_call(): void
    {
        [$guard, $recorder, $logger] = $this->guard();

        foreach (MetricCatalog::FORBIDDEN_LABELS as $label) {
            $guard->increment(MetricCatalog::ATTEMPTS, [$label => 'x']);
        }

        self::assertSame([], $recorder->calls);
        self::assertSame(['warning messaging.metrics_rejected'], $logger->lines, 'logged once a minute, not for each call');
    }

    public function test_a_metric_that_is_not_in_the_catalog_or_has_the_wrong_type_is_refused(): void
    {
        [$guard, $recorder] = $this->guard();

        $guard->increment('messaging_made_up_total');
        $guard->gauge(MetricCatalog::ATTEMPTS, 1);
        $guard->observe(MetricCatalog::CIRCUITS, 1);

        self::assertSame([], $recorder->calls);
    }

    public function test_event_type_is_a_label_of_the_recorded_counter_only_when_asked_for(): void
    {
        [$off, $recorderOff] = $this->guard(false);
        [$on, $recorderOn] = $this->guard(true);

        $off->increment(MetricCatalog::RECORDED, ['duplicate' => 'false', 'event_type' => 'order.paid']);
        $on->increment(MetricCatalog::RECORDED, ['duplicate' => 'false', 'event_type' => 'order.paid']);
        $on->increment(MetricCatalog::ATTEMPTS, ['event_type' => 'order.paid']);

        self::assertSame([], $recorderOff->calls);
        self::assertCount(1, $recorderOn->calls);
    }

    public function test_a_recorder_that_throws_never_throws_into_the_caller(): void
    {
        $logger = new RecordingLogger;
        $guard = new GuardedMetrics($this->throwing(), $logger, new FrozenClock);

        $guard->increment(MetricCatalog::PLANNED);
        $guard->gauge(MetricCatalog::CIRCUITS, 1, ['state' => 'open']);
        $guard->observe(MetricCatalog::END_TO_END, 1.0);

        self::assertSame(['warning messaging.metrics_failed'], $logger->lines);
    }

    public function test_the_failure_is_logged_again_after_a_minute(): void
    {
        $logger = new RecordingLogger;
        $clock = new FrozenClock;
        $guard = new GuardedMetrics($this->throwing(), $logger, $clock);

        $guard->increment(MetricCatalog::PLANNED);
        $clock->advance(59);
        $guard->increment(MetricCatalog::PLANNED);
        self::assertCount(1, $logger->lines);

        $clock->advance(1);
        $guard->increment(MetricCatalog::PLANNED);
        self::assertCount(2, $logger->lines);
    }

    public function test_a_logger_that_throws_does_not_break_it_either(): void
    {
        $logger = new class extends AbstractLogger
        {
            /**
             * @param  array<string, mixed>  $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('log channel down');
            }
        };
        $guard = new GuardedMetrics($this->throwing(), $logger, new FrozenClock);

        $guard->increment(MetricCatalog::PLANNED);

        $this->addToAssertionCount(1);
    }

    public function test_every_type_in_the_catalog_has_a_method_that_can_carry_it(): void
    {
        self::assertSame([MetricType::Counter, MetricType::Gauge, MetricType::Histogram], MetricType::cases());
    }

    /**
     * @return array{GuardedMetrics, RecordingMetrics, RecordingLogger}
     */
    private function guard(bool $eventType = false): array
    {
        $recorder = new RecordingMetrics;
        $logger = new RecordingLogger;

        return [new GuardedMetrics($recorder, $logger, new FrozenClock, $eventType), $recorder, $logger];
    }

    private function throwing(): MetricsRecorder
    {
        return new class implements MetricsRecorder
        {
            public function increment(string $name, array $labels = [], float $by = 1): void
            {
                throw new \RuntimeException('backend down');
            }

            public function gauge(string $name, float $value, array $labels = []): void
            {
                throw new \RuntimeException('backend down');
            }

            public function observe(string $name, float $value, array $labels = []): void
            {
                throw new \RuntimeException('backend down');
            }
        };
    }

    public function test_the_log_recorder_writes_each_metric_as_a_debug_line_and_the_null_recorder_nothing(): void
    {
        $logger = new RecordingLogger;
        $log = new LogMetricsRecorder($logger);

        $log->increment(MetricCatalog::PLANNED, [], 2);
        $log->gauge(MetricCatalog::CIRCUITS, 1, ['state' => 'open']);
        $log->observe(MetricCatalog::END_TO_END, 0.5);
        (new NullMetricsRecorder)->increment('anything');

        self::assertSame(['debug messaging.metric', 'debug messaging.metric', 'debug messaging.metric'], $logger->lines);
        self::assertStringContainsString('[metric] => messaging_circuits', $logger->everything[1]);
        self::assertStringContainsString('[type] => gauge', $logger->everything[1]);
    }
}
