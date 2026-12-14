<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\ThrowingMetrics;
use PHPUnit\Framework\Attributes\DataProvider;

final class ThrowingMetricsRecorderTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_a_metrics_backend_that_is_down_changes_no_delivery(string $server): void
    {
        config()->set('reliable-messaging.observability.metrics_recorder', ThrowingMetrics::class);
        $db = $this->circuitDatabase($server);
        $this->application()->forgetInstance(EventPublisher::class);
        $endpoint = $this->insertEndpoint($db);
        $this->pending($db, 6, ['max_attempts' => 3], $endpoint);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(200));

        $summary = $this->work();

        self::assertSame(6, $db->table('outbox_deliveries')->where('status', 'delivered')->count());
        self::assertSame(6, $db->table('outbox_attempts')->count());
        self::assertSame(6, $summary->processed);
        self::assertFalse($summary->failed());
        self::assertContains('warning messaging.metrics_failed', $this->logger->lines);
        self::assertCount(1, array_keys($this->logger->lines, 'warning messaging.metrics_failed', true), 'once a minute, not once per metric');
    }

    #[DataProvider('engines')]
    public function test_failures_retries_and_dead_letters_still_work_while_the_backend_is_down(string $server): void
    {
        config()->set('reliable-messaging.observability.metrics_recorder', ThrowingMetrics::class);
        config()->set('reliable-messaging.circuit_breaker.enabled', false);
        $db = $this->circuitDatabase($server);
        $this->application()->forgetInstance(EventPublisher::class);
        $this->pending($db, 2, ['max_attempts' => 2]);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(400));

        $this->work();

        self::assertSame(2, $db->table('outbox_deliveries')->where('status', 'dead_lettered')->count());
    }
}
