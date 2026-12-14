<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitOpened;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProbeFailureReopensWithBackoffTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_each_failed_probe_waits_twice_as_long_up_to_the_cap(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->failTimes($db, $endpoint, 5);
        $openedAt = $this->breaker($db, $endpoint)['opened_at'];
        $waits = [];

        for ($probe = 1; $probe <= 6; $probe++) {
            $this->setBreaker($db, $endpoint, ['next_probe_at' => gmdate('Y-m-d H:i:s', time() - 5)]);
            $this->sendOne($db, $endpoint, TransportResult::response(503));

            $row = $this->breaker($db, $endpoint);
            self::assertSame('open', $row['state']);
            self::assertNull($row['probe_token']);
            self::assertSame($openedAt, $row['opened_at'], 'open since the first trip');
            $waits[] = [$this->number($row['consecutive_trips']), $this->secondsFromNow($row['next_probe_at'])];
        }

        // 60 s was the first cooldown. The failed probes make it 120, 240, 480, 900 and stay at 900.
        self::assertSame([2, 3, 4, 5, 6, 7], array_column($waits, 0));
        foreach ([120, 240, 480, 900, 900, 900] as $i => $expected) {
            self::assertEqualsWithDelta($expected, $waits[$i][1], 3);
        }

        self::assertCount(7, $this->published(CircuitOpened::class), 'the first opening and six failed probes');
    }

    #[DataProvider('engines')]
    public function test_a_failed_probe_is_a_real_attempt_that_follows_the_retry_policy(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint, nextProbeIn: -5);
        [$id] = $this->pending($db, 1, [], $endpoint);
        $this->transport->willReturn(TransportResult::response(503));

        $this->deliver($this->claimOne());

        $row = $this->delivery($db, $id);
        self::assertSame(['pending', 1, 0], [$row['status'], $this->number($row['attempt_count']), $this->number($row['deferral_count'])]);
        self::assertCount(1, $this->attempts($db, $id));
        self::assertGreaterThan(0, $this->secondsFromNow($row['available_at']));
    }
}
