<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryResult;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitClosed;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitHalfOpened;
use Gajendrarahul\ReliableMessaging\Laravel\Settings;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProbeSuccessClosesTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_the_first_delivery_after_the_cooldown_is_the_probe_and_a_success_closes_the_circuit(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint, nextProbeIn: -5);

        $report = $this->sendOne($db, $endpoint, TransportResult::response(200));

        self::assertSame(DeliveryResult::Delivered, $report->result);
        $row = $this->breaker($db, $endpoint);
        self::assertSame(['closed', 0, 0, null, null, null], [
            $row['state'], $this->number($row['consecutive_failures']), $this->number($row['consecutive_trips']), $row['probe_token'], $row['probe_expires_at'], $row['next_probe_at'],
        ]);
        self::assertNotNull($row['last_success_at']);

        $half = $this->published(CircuitHalfOpened::class);
        $closed = $this->published(CircuitClosed::class);
        self::assertCount(1, $half);
        self::assertSame($endpoint, $half[0]->endpointId);
        self::assertCount(1, $closed);
        self::assertEqualsWithDelta(120, $closed[0]->openDurationSeconds, 3, 'open since 120 seconds ago');
    }

    #[DataProvider('engines')]
    public function test_only_one_caller_gets_the_probe_and_the_others_wait_for_it(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint, nextProbeIn: -5);
        $tenant = $this->tenant();
        $id = $this->endpointId($endpoint);

        $first = $this->breakerOf()->acquire($tenant, $id);
        $second = $this->breakerOf()->acquire($tenant, $id);
        $third = $this->breakerOf()->acquire($tenant, $id);

        self::assertNotNull($first->probeToken);
        self::assertNull($first->deferSeconds);
        foreach ([$second, $third] as $other) {
            self::assertNull($other->probeToken);
            self::assertSame(DeferReason::ProbeInProgress, $other->reason);
            self::assertGreaterThanOrEqual(5, $other->deferSeconds);
        }

        $row = $this->breaker($db, $endpoint);
        self::assertSame(['half_open', $first->probeToken], [$row['state'], $row['probe_token']]);
        self::assertEqualsWithDelta($this->application()->make(Settings::class)->circuit->probeLeaseSeconds, $this->secondsFromNow($row['probe_expires_at']), 3);
    }

    #[DataProvider('engines')]
    public function test_deliveries_wait_while_the_probe_is_out(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint, nextProbeIn: -5);
        // Somebody else holds the probe.
        $this->breakerOf()->acquire($this->tenant(), $this->endpointId($endpoint));
        [$id] = $this->pending($db, 1, [], $endpoint);

        $report = $this->deliver($this->claimOne());

        self::assertSame(DeliveryResult::Deferred, $report->result);
        $row = $this->delivery($db, $id);
        self::assertEquals([0, 1], [$row['attempt_count'], $row['deferral_count']]);
        self::assertSame([], $this->transport->requests());
        self::assertSame('half_open', $this->breaker($db, $endpoint)['state']);
    }
}
