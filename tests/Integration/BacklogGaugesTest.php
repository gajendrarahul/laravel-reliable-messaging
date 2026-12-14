<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\OutboxWorker;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingMetrics;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;

final class BacklogGaugesTest extends CircuitTestCase
{
    private RecordingMetrics $metrics;

    private function observed(string $server): Connection
    {
        config()->set('reliable-messaging.observability.metrics_recorder', RecordingMetrics::class);
        $this->application()->singleton(RecordingMetrics::class);
        $db = $this->circuitDatabase($server);
        $this->application()->forgetInstance(EventPublisher::class);
        $this->metrics = $this->application()->make(RecordingMetrics::class);

        return $db;
    }

    /** @return array<string, float> the last value of a gauge, by its label value */
    private function gauge(string $name, string $label): array
    {
        $found = [];

        foreach ($this->metrics->of($name) as [$kind, , $value, $labels]) {
            self::assertSame('gauge', $kind);
            $found[$labels[$label] ?? ''] = $value;
        }

        return $found;
    }

    #[DataProvider('engines')]
    public function test_status_with_metrics_sets_every_backlog_gauge(string $server): void
    {
        $db = $this->observed($server);
        $endpoint = $this->insertEndpoint($db);
        $this->pending($db, 3, ['available_at' => gmdate('Y-m-d H:i:s', time() - 120)], $endpoint);
        $this->bulk($db, 2, $endpoint, 'dead_lettered');
        $this->openCircuit($db, $endpoint, nextProbeIn: 300);
        $this->insertInboxMessage($db, ['available_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $this->insertInboxMessage($db, ['status' => 'dead_lettered', 'dead_lettered_at' => gmdate('Y-m-d H:i:s')]);

        $kernel = $this->application()->make(Kernel::class);
        self::assertSame(0, $kernel->call('outbox:status', ['--metrics' => true, '--json' => true]), $kernel->output());

        self::assertSame(['pending' => 3.0, 'in_flight' => 0.0, 'dead_lettered' => 2.0], $this->gauge(MetricCatalog::OUTBOX_BACKLOG, 'status'));
        self::assertSame(['pending' => 1.0, 'processing' => 0.0, 'dead_lettered' => 1.0], $this->gauge(MetricCatalog::INBOX_BACKLOG, 'status'));
        self::assertSame(['closed' => 0.0, 'open' => 1.0, 'half_open' => 0.0], $this->gauge(MetricCatalog::CIRCUITS, 'state'));
        self::assertEqualsWithDelta(120.0, $this->gauge(MetricCatalog::OUTBOX_OLDEST_PENDING, '')[''], 5.0);
        self::assertEqualsWithDelta(60.0, $this->gauge(MetricCatalog::INBOX_OLDEST_PENDING, '')[''], 5.0);
    }

    #[DataProvider('engines')]
    public function test_a_report_of_a_part_of_the_data_does_not_set_the_gauges(string $server): void
    {
        $db = $this->observed($server);
        $endpoint = $this->insertEndpoint($db);
        $this->pending($db, 2, [], $endpoint);
        $this->insertInboxMessage($db);
        $kernel = $this->application()->make(Kernel::class);

        self::assertSame(2, $kernel->call('outbox:status', ['--metrics' => true, '--endpoint' => $endpoint, '--tenant' => ['default']]), $kernel->output());
        self::assertSame(2, $kernel->call('outbox:status', ['--metrics' => true, '--tenant' => ['default']]), $kernel->output());
        self::assertSame(2, $kernel->call('outbox:status', ['--metrics' => true, '--endpoint' => $endpoint]), $kernel->output());
        self::assertSame([], $this->metrics->of(MetricCatalog::OUTBOX_BACKLOG));
        self::assertSame([], $this->metrics->of(MetricCatalog::INBOX_BACKLOG));

        self::assertSame(0, $kernel->call('outbox:status', ['--metrics' => true, '--all-tenants' => true]), $kernel->output());
        self::assertNotSame([], $this->metrics->of(MetricCatalog::INBOX_BACKLOG));
    }

    #[DataProvider('engines')]
    public function test_a_status_run_without_the_option_sets_no_gauge(string $server): void
    {
        $db = $this->observed($server);
        $this->pending($db, 1);

        $this->application()->make(Kernel::class)->call('outbox:status');

        self::assertSame([], $this->metrics->of(MetricCatalog::OUTBOX_BACKLOG));
    }

    #[DataProvider('engines')]
    public function test_a_worker_sets_the_gauges_once_per_interval_not_once_per_cycle(string $server): void
    {
        $db = $this->observed($server);
        config()->set('reliable-messaging.observability.backlog_collect_interval_seconds', 3600);
        $this->pending($db, 5);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(200));

        $this->work(new WorkerOptions(batch: 1, memoryMb: 4096, stopWhenEmpty: true));

        self::assertCount(3, $this->metrics->of(MetricCatalog::OUTBOX_BACKLOG), 'one collection: one gauge for each of three states');
        self::assertGreaterThan(1, count($this->metrics->of(MetricCatalog::CLAIM_BATCH_SIZE)), 'and several cycles ran');
    }

    #[DataProvider('engines')]
    public function test_a_worker_that_serves_only_some_tenants_sets_no_gauge(string $server): void
    {
        $db = $this->observed($server);
        $this->pending($db, 2);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(200));

        $this->work(new WorkerOptions(batch: 10, memoryMb: 4096, stopWhenEmpty: true, excludeTenants: ['someone-else']));

        self::assertSame([], $this->metrics->of(MetricCatalog::OUTBOX_BACKLOG));
        self::assertNotSame([], $this->metrics->of(MetricCatalog::CLAIM_BATCH_SIZE), 'it did work');
    }

    #[DataProvider('engines')]
    public function test_a_broken_backlog_query_does_not_stop_the_worker(string $server): void
    {
        $db = $this->observed($server);
        $this->pending($db, 2);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(200));
        $db->getSchemaBuilder()->drop('outbox_circuit_breakers');
        config()->set('reliable-messaging.circuit_breaker.enabled', false);
        $this->application()->forgetInstance(OutboxWorker::class);

        $summary = $this->work();

        self::assertSame(2, $db->table('outbox_deliveries')->where('status', 'delivered')->count());
        self::assertFalse($summary->failed());
        self::assertContains('warning messaging.metrics_failed', $this->logger->lines);
    }

    #[DataProvider('engines')]
    public function test_without_a_metrics_recorder_a_worker_runs_no_backlog_queries(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->pending($db, 2);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(200));
        $grouped = [];
        $db->listen(function (QueryExecuted $query) use (&$grouped): void {
            if (stripos($query->sql, 'tenant_id, status') !== false && stripos($query->sql, 'group by') !== false) {
                $grouped[] = $query->sql;
            }
        });

        $this->work();

        self::assertSame([], $grouped);
    }
}
