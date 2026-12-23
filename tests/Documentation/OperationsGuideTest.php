<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Documentation;

use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Tests\Support\DocExamples;
use Gajendrarahul\ReliableMessaging\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Prometheus\CollectorRegistry;

/** docs/guides/operations.md */
final class OperationsGuideTest extends TestCase
{
    public function test_the_schedule(): void
    {
        (new DocExamples('docs/guides/operations.md'))->run('schedule');

        self::assertCount(3, $this->application()->make(Schedule::class)->events());
    }

    public function test_the_prometheus_adapter(): void
    {
        require_once DocExamples::root().'/tests/Support/Fixtures/PrometheusStub.php';

        $guide = new DocExamples('docs/guides/operations.md');
        $guide->run('prometheus');
        $guide->run('prometheus-binding');
        $config = $guide->run('prometheus-config')['returned'];
        self::assertIsArray($config);
        self::assertIsArray($config['observability']);
        $class = $config['observability']['metrics_recorder'];
        self::assertIsString($class);

        $recorder = $this->application()->make($class);
        self::assertInstanceOf(MetricsRecorder::class, $recorder);

        $recorder->increment(MetricCatalog::REPLAYS, ['direction' => 'outbound'], 2);
        $recorder->gauge(MetricCatalog::CIRCUITS, 1, ['state' => 'open']);
        $recorder->observe(MetricCatalog::END_TO_END, 0.5);

        $metrics = $this->application()->make(CollectorRegistry::class)->metrics;
        self::assertSame([['incBy', 2.0, ['outbound']]], $metrics[MetricCatalog::REPLAYS]->calls);
        self::assertSame([['set', 1.0, ['open']]], $metrics[MetricCatalog::CIRCUITS]->calls);
        self::assertSame([['observe', 0.5, []]], $metrics[MetricCatalog::END_TO_END]->calls);
    }
}
