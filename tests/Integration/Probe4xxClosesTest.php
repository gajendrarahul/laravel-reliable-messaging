<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitClosed;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class Probe4xxClosesTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_a_permanent_4xx_proves_the_endpoint_is_up_and_closes_the_circuit(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint, nextProbeIn: -5, trips: 3);

        $this->sendOne($db, $endpoint, TransportResult::response(422));

        $row = $this->breaker($db, $endpoint);
        self::assertSame(['closed', 0, 0], [$row['state'], $this->number($row['consecutive_failures']), $this->number($row['consecutive_trips'])]);
        self::assertCount(1, $this->published(CircuitClosed::class));
    }

    #[DataProvider('engines')]
    public function test_an_outcome_that_says_nothing_gives_the_probe_back_at_once(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint, nextProbeIn: -5, trips: 3);
        $before = $this->breaker($db, $endpoint);

        // The receiver refused the signature: that is about us, not about its health.
        $this->sendOne($db, $endpoint, TransportResult::response(401));

        $row = $this->breaker($db, $endpoint);
        self::assertSame(['open', 3, null, null], [$row['state'], $this->number($row['consecutive_trips']), $row['probe_token'], $row['probe_expires_at']]);
        self::assertSame($before['next_probe_at'], $row['next_probe_at'], 'still due, so the next delivery can probe');
        self::assertSame([], $this->published(CircuitClosed::class));

        $next = $this->breakerOf()->acquire($this->tenant(), $this->endpointId($endpoint));
        self::assertNotNull($next->probeToken);
    }
}
