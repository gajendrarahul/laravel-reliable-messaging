<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryResult;
use Gajendrarahul\ReliableMessaging\Contracts\RandomSource;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeferred;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\FixedRandomSource;
use PHPUnit\Framework\Attributes\DataProvider;

final class CircuitOpenDefersTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_an_open_circuit_defers_without_sending_or_using_an_attempt(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint, nextProbeIn: 300);
        [$id] = $this->pending($db, 1, [], $endpoint);

        $report = $this->deliver($this->claimOne());

        self::assertSame(DeliveryResult::Deferred, $report->result);
        $row = $this->delivery($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertEquals([0, 1], [$row['attempt_count'], $row['deferral_count']]);
        self::assertNull($row['lease_token']);
        self::assertEqualsWithDelta(300, $this->secondsFromNow($row['available_at']), 2);
        self::assertSame([], $this->attempts($db, $id));
        self::assertSame([], $this->transport->requests());

        $events = $this->published(DeliveryDeferred::class);
        self::assertCount(1, $events);
        self::assertSame(['circuit_open', $id, $endpoint], [$events[0]->reason, $events[0]->deliveryId, $events[0]->endpointId]);
    }

    #[DataProvider('engines')]
    public function test_the_deferral_is_spread_by_up_to_five_seconds(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->application()->instance(RandomSource::class, new FixedRandomSource(true));
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint, nextProbeIn: 300);
        [$id] = $this->pending($db, 1, [], $endpoint);

        $this->deliver($this->claimOne());

        self::assertEqualsWithDelta(305, $this->secondsFromNow($this->delivery($db, $id)['available_at']), 2);
    }

    #[DataProvider('engines')]
    public function test_a_long_outage_never_dead_letters_the_backlog(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        // Three attempts each: if deferral used them up, this backlog would die.
        $ids = $this->pending($db, 12, ['max_attempts' => 3], $endpoint);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(503));

        for ($round = 0; $round < 6; $round++) {
            $db->table('outbox_deliveries')->where('status', 'pending')->update(['available_at' => self::LONG_AGO]);
            $this->work();
        }

        self::assertSame('open', $this->breaker($db, $endpoint)['state']);

        $counts = [];
        foreach ($ids as $id) {
            $row = $this->delivery($db, $id);
            self::assertSame('pending', $row['status']);
            self::assertLessThanOrEqual(1, $this->number($row['attempt_count']));
            $counts[] = $this->number($row['attempt_count']);
        }

        // The five that opened the circuit used an attempt each. The rest used none.
        self::assertSame(5, array_sum($counts));
        self::assertCount(5, $this->transport->requests());
        self::assertSame(5, $db->table('outbox_attempts')->count());
        self::assertGreaterThanOrEqual(7, $this->number($db->table('outbox_deliveries')->sum('deferral_count')));
    }

    #[DataProvider('engines')]
    public function test_another_endpoint_is_not_held_back(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $broken = $this->insertEndpoint($db, ['name' => 'broken']);
        $fine = $this->insertEndpoint($db, ['name' => 'fine']);
        $this->openCircuit($db, $broken, nextProbeIn: 300);
        $this->pending($db, 1, [], $broken);
        [$sent] = $this->pending($db, 1, [], $fine);
        $this->transport->willReturn(TransportResult::response(200));

        $this->work();

        self::assertSame('delivered', $this->delivery($db, $sent)['status']);
    }
}
