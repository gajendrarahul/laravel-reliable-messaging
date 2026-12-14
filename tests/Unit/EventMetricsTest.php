<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Observability\EventMetrics;
use Gajendrarahul\ReliableMessaging\Application\Observability\MeteredEventPublisher;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitClosed;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitHalfOpened;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitOpened;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxDuplicateReceived;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageProcessed;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageReceived;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageReplayed;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxRequestRejected;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryAttemptFailed;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeferred;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryLeaseExpired;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryReplayed;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliverySucceeded;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageRecorded;
use Gajendrarahul\ReliableMessaging\Events\Outbox\StaleLeaseResultDiscarded;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingEventPublisher;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingMetrics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventMetricsTest extends TestCase
{
    private const NOW = '2026-01-01 00:00:00';

    /**
     * @return array<string, array{object, string, array<string, string>, float}> event, metric, labels, value
     */
    public static function mapping(): array
    {
        $at = new \DateTimeImmutable(self::NOW);

        return [
            'recorded' => [new MessageRecorded('t', null, $at, 'm', 'order.paid', 2, false), MetricCatalog::RECORDED, ['duplicate' => 'false'], 1.0],
            'recorded again' => [new MessageRecorded('t', null, $at, 'm', 'order.paid', 0, true), MetricCatalog::RECORDED, ['duplicate' => 'true'], 1.0],
            'planned' => [new MessageRecorded('t', null, $at, 'm', 'order.paid', 3, false), MetricCatalog::PLANNED, [], 3.0],
            'success' => [new DeliverySucceeded('t', null, $at, 'w', 'm', 'd', 'e', 1, 204, 250), MetricCatalog::ATTEMPTS, ['outcome' => 'delivered', 'failure_class' => 'none', 'status_class' => '2xx'], 1.0],
            'success time' => [new DeliverySucceeded('t', null, $at, 'w', 'm', 'd', 'e', 1, 200, 250), MetricCatalog::DURATION, ['outcome' => 'delivered'], 0.25],
            'transient failure' => [new DeliveryAttemptFailed('t', null, $at, 'w', 'm', 'd', 'e', 1, 'transient', 'http_503', 503, 40), MetricCatalog::ATTEMPTS, ['outcome' => 'transient_failure', 'failure_class' => 'transient', 'status_class' => '5xx'], 1.0],
            'failure without an answer' => [new DeliveryAttemptFailed('t', null, $at, 'w', 'm', 'd', 'e', 1, 'transient', 'connect_timeout', null, null), MetricCatalog::ATTEMPTS, ['outcome' => 'transient_failure', 'failure_class' => 'transient', 'status_class' => 'none'], 1.0],
            'deferred' => [new DeliveryDeferred('t', $at, 'w', 'm', 'd', 'e', 'circuit_open', $at), MetricCatalog::DEFERRED, ['reason' => 'circuit_open'], 1.0],
            'dead letter' => [new DeliveryDeadLettered('t', null, $at, 'w', 'm', 'd', 'e', 'not_retryable', 1, 'permanent'), MetricCatalog::DEAD_LETTERS, ['direction' => 'outbound', 'failure_class' => 'permanent'], 1.0],
            'inbox dead letter' => [new InboxMessageDeadLettered('t', null, $at, 'w', 'i', 'attempts_exhausted', 5, 'transient'), MetricCatalog::DEAD_LETTERS, ['direction' => 'inbound', 'failure_class' => 'transient'], 1.0],
            'replay' => [new DeliveryReplayed('t', $at, 'm', 'd', 'e', 'ops', 'fixed', 5), MetricCatalog::REPLAYS, ['direction' => 'outbound'], 1.0],
            'inbox replay' => [new InboxMessageReplayed('t', $at, 'i', 'ops', null), MetricCatalog::REPLAYS, ['direction' => 'inbound'], 1.0],
            'lease expired' => [new DeliveryLeaseExpired('t', $at, 'w', 'm', 'd', 'e', 1, true, 'w2'), MetricCatalog::LEASE_EXPIRATIONS, ['direction' => 'outbound', 'attempt_started' => 'true'], 1.0],
            'stale result' => [new StaleLeaseResultDiscarded('t', null, $at, 'w', 'm', 'd', 'e', 1, 'delivered'), MetricCatalog::STALE_RESULTS, ['direction' => 'outbound'], 1.0],
            'circuit opened' => [new CircuitOpened('t', $at, 'w', 'e', 5, $at), MetricCatalog::CIRCUIT_TRANSITIONS, ['to' => 'open'], 1.0],
            'circuit half open' => [new CircuitHalfOpened('t', $at, 'w', 'e'), MetricCatalog::CIRCUIT_TRANSITIONS, ['to' => 'half_open'], 1.0],
            'circuit closed' => [new CircuitClosed('t', $at, 'w', 'e', 300), MetricCatalog::CIRCUIT_TRANSITIONS, ['to' => 'closed'], 1.0],
            'inbox accepted' => [new InboxMessageReceived('t', null, $at, 'i', 'stripe', 'x'), MetricCatalog::INBOX_REQUESTS, ['source' => 'stripe', 'result' => 'accepted'], 1.0],
            'inbox duplicate' => [new InboxDuplicateReceived('t', null, $at, 'i', 'stripe', 2, true), MetricCatalog::INBOX_REQUESTS, ['source' => 'stripe', 'result' => 'duplicate'], 1.0],
            'inbox bad signature' => [new InboxRequestRejected('t', $at, 'stripe', 'unauthorized', 401), MetricCatalog::INBOX_REQUESTS, ['source' => 'stripe', 'result' => 'rejected_signature'], 1.0],
            'inbox too big' => [new InboxRequestRejected('t', $at, 'stripe', 'payload_too_large', 413), MetricCatalog::INBOX_REQUESTS, ['source' => 'stripe', 'result' => 'rejected_size'], 1.0],
            'inbox unknown tenant' => [new InboxRequestRejected(null, $at, 'stripe', 'unknown_tenant', 404), MetricCatalog::INBOX_REQUESTS, ['source' => 'stripe', 'result' => 'rejected_tenant'], 1.0],
            'inbox bad payload' => [new InboxRequestRejected('t', $at, 'stripe', 'invalid_payload', 400), MetricCatalog::INBOX_REQUESTS, ['source' => 'stripe', 'result' => 'error'], 1.0],
            'a source nobody configured' => [new InboxRequestRejected(null, $at, 'attacker-'.'x1', 'unknown_source', 404), MetricCatalog::INBOX_REQUESTS, ['source' => 'unknown', 'result' => 'rejected_tenant'], 1.0],
            'inbox processed' => [new InboxMessageProcessed('t', null, $at, 'w', 'i', 'p', 1, 1500, 'stripe'), MetricCatalog::INBOX_DURATION, ['source' => 'stripe', 'outcome' => 'processed'], 1.5],
        ];
    }

    /**
     * @param  array<string, string>  $labels
     */
    #[DataProvider('mapping')]
    public function test_an_event_becomes_the_documented_metric(object $event, string $metric, array $labels, float $value): void
    {
        $recorder = new RecordingMetrics;

        (new EventMetrics($recorder, ['stripe']))->handle($event);

        $calls = $recorder->of($metric, $labels);
        self::assertCount(1, $calls, "{$metric} ".json_encode($labels).' in '.json_encode($recorder->calls));
        self::assertEqualsWithDelta($value, $calls[0][2], 0.0001);
    }

    public function test_a_message_recorded_again_plans_no_deliveries(): void
    {
        $recorder = new RecordingMetrics;

        (new EventMetrics($recorder))->handle(new MessageRecorded('t', null, new \DateTimeImmutable(self::NOW), 'm', 'x', 2, true));

        self::assertSame([], $recorder->of(MetricCatalog::PLANNED));
    }

    public function test_the_event_type_label_is_added_only_when_the_configuration_asks_for_it(): void
    {
        $with = new RecordingMetrics;
        $without = new RecordingMetrics;
        $event = new MessageRecorded('t', null, new \DateTimeImmutable(self::NOW), 'm', 'order.paid', 1, false);

        (new EventMetrics($with, [], true))->handle($event);
        (new EventMetrics($without, [], false))->handle($event);

        self::assertSame(['duplicate' => 'false', 'event_type' => 'order.paid'], $with->of(MetricCatalog::RECORDED)[0][3]);
        self::assertSame(['duplicate' => 'false'], $without->of(MetricCatalog::RECORDED)[0][3]);
    }

    public function test_no_metric_uses_a_tenant_endpoint_or_message_id_as_a_label(): void
    {
        $recorder = new RecordingMetrics;
        $metrics = new EventMetrics($recorder, ['stripe']);

        foreach (self::mapping() as [$event]) {
            $metrics->handle($event);
        }

        self::assertNotSame([], $recorder->calls);

        foreach ($recorder->calls as [, $name, , $labels]) {
            self::assertSame([], array_values(array_intersect(array_keys($labels), MetricCatalog::FORBIDDEN_LABELS)), $name);
        }
    }

    public function test_delivery_succeeded_is_counted_but_not_published_when_it_is_switched_off(): void
    {
        $recorder = new RecordingMetrics;
        $inner = new RecordingEventPublisher;
        $publisher = new MeteredEventPublisher($inner, new EventMetrics($recorder), false);
        $at = new \DateTimeImmutable(self::NOW);

        $publisher->publish(new DeliverySucceeded('t', null, $at, 'w', 'm', 'd', 'e', 1, 200, 10));
        $publisher->publish(new DeliveryDeferred('t', $at, 'w', 'm', 'd', 'e', 'circuit_open', $at));

        self::assertSame(1.0, $recorder->total(MetricCatalog::ATTEMPTS));
        self::assertCount(1, $inner->published);
        self::assertInstanceOf(DeliveryDeferred::class, $inner->published[0]);
    }
}
