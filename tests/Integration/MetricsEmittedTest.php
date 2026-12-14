<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingMetrics;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** Real deliveries through the service provider's own wiring: configured recorder, guard and publisher. */
final class MetricsEmittedTest extends CircuitTestCase
{
    private RecordingMetrics $metrics;

    private function observed(string $server): Connection
    {
        config()->set('reliable-messaging.observability.metrics_recorder', RecordingMetrics::class);
        $this->application()->singleton(RecordingMetrics::class);
        $db = $this->circuitDatabase($server);
        // The harness records events; this test wants the publisher the provider builds.
        $this->application()->forgetInstance(EventPublisher::class);
        $this->metrics = $this->application()->make(RecordingMetrics::class);

        return $db;
    }

    #[DataProvider('engines')]
    public function test_attempts_durations_claims_and_the_delivery_counts_are_recorded(string $server): void
    {
        $db = $this->observed($server);
        $endpoint = $this->insertEndpoint($db);
        $this->pending($db, 3, [], $endpoint);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(204));

        $this->work();

        self::assertSame(3.0, $this->metrics->total(MetricCatalog::ATTEMPTS, ['outcome' => 'delivered', 'failure_class' => 'none', 'status_class' => '2xx']));
        self::assertCount(3, $this->metrics->of(MetricCatalog::DURATION, ['outcome' => 'delivered']));
        $claims = $this->metrics->of(MetricCatalog::CLAIM_DURATION);
        self::assertNotSame([], $claims);
        self::assertSame(['direction' => 'outbound', 'driver' => str_starts_with($server, 'pgsql') ? 'pgsql' : 'mysql'], $claims[0][3]);
        $sizes = array_map(static fn (array $call): float => $call[2], $this->metrics->of(MetricCatalog::CLAIM_BATCH_SIZE, ['direction' => 'outbound']));
        self::assertSame(3.0, array_sum($sizes));
    }

    #[DataProvider('engines')]
    public function test_the_time_from_recording_to_delivery_is_observed_once_per_success(string $server): void
    {
        $db = $this->observed($server);
        $endpoint = $this->insertEndpoint($db);
        $message = $this->insertMessage($db, ['recorded_at' => gmdate('Y-m-d H:i:s', time() - 90)]);
        $this->insertDelivery($db, $message, $endpoint, ['available_at' => '2026-01-01 00:00:00']);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(200));

        $this->work();

        $observed = $this->metrics->of(MetricCatalog::END_TO_END, []);
        self::assertCount(1, $observed);
        self::assertEqualsWithDelta(90.0, $observed[0][2], 5.0);
    }

    #[DataProvider('engines')]
    public function test_a_failed_attempt_has_no_end_to_end_time(string $server): void
    {
        $db = $this->observed($server);
        $this->pending($db, 1, [], $this->insertEndpoint($db));
        $this->transport->using(static fn (): TransportResult => TransportResult::response(503));

        $this->work();

        self::assertSame([], $this->metrics->of(MetricCatalog::END_TO_END));
    }

    #[DataProvider('engines')]
    public function test_a_failure_and_a_dead_letter_are_counted_with_their_class(string $server): void
    {
        $db = $this->observed($server);
        $endpoint = $this->insertEndpoint($db);
        $this->pending($db, 1, ['max_attempts' => 5], $endpoint);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(400));

        $this->work();

        self::assertSame(1.0, $this->metrics->total(MetricCatalog::ATTEMPTS, ['outcome' => 'permanent_failure', 'failure_class' => 'permanent', 'status_class' => '4xx']));
        self::assertSame(1.0, $this->metrics->total(MetricCatalog::DEAD_LETTERS, ['direction' => 'outbound', 'failure_class' => 'permanent']));
    }

    #[DataProvider('engines')]
    public function test_an_open_circuit_counts_its_transitions_and_its_deferrals(string $server): void
    {
        $db = $this->observed($server);
        $endpoint = $this->insertEndpoint($db);
        $this->failTimes($db, $endpoint, 5);
        $this->pending($db, 1, [], $endpoint);
        $this->work();

        self::assertSame(1.0, $this->metrics->total(MetricCatalog::CIRCUIT_TRANSITIONS, ['to' => 'open']));
        self::assertSame(1.0, $this->metrics->total(MetricCatalog::DEFERRED, ['reason' => 'circuit_open']));
    }

    #[DataProvider('engines')]
    public function test_a_recorder_that_is_not_configured_costs_nothing_and_changes_nothing(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->pending($db, 2);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(200));

        $this->work();

        self::assertSame(2, $db->table('outbox_deliveries')->where('status', 'delivered')->count());
    }

    public function test_a_metric_recorder_that_is_not_a_recorder_is_refused_at_boot(): void
    {
        config()->set('reliable-messaging.observability.metrics_recorder', \stdClass::class);

        $this->expectException(InvalidConfiguration::class);
        $this->application()->make(Settings::class);
    }
}
