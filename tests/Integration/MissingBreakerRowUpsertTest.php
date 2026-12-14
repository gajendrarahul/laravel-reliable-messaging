<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class MissingBreakerRowUpsertTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_a_missing_row_is_made_and_the_delivery_is_allowed(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        self::assertSame(0, $db->table('outbox_circuit_breakers')->count());

        $decision = $this->breakerOf()->acquire($this->tenant(), $this->endpointId($endpoint));

        self::assertNull($decision->deferSeconds);
        self::assertNull($decision->probeToken);
        $row = $this->breaker($db, $endpoint);
        self::assertSame(['closed', 'default', 0], [$row['state'], $row['tenant_id'], $this->number($row['consecutive_failures'])]);
    }

    #[DataProvider('engines')]
    public function test_asking_twice_leaves_one_row(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);

        $this->breakerOf()->acquire($this->tenant(), $this->endpointId($endpoint));
        $this->breakerOf()->acquire($this->tenant(), $this->endpointId($endpoint));

        self::assertSame(1, $db->table('outbox_circuit_breakers')->count());
    }

    #[DataProvider('engines')]
    public function test_a_failure_that_finds_no_row_is_still_counted(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->pending($db, 1, [], $endpoint);
        $claimed = $this->claimOne();
        $this->breakerOf()->acquire($this->tenant(), $this->endpointId($endpoint));
        $db->table('outbox_circuit_breakers')->delete();
        $this->transport->willReturn(TransportResult::response(503));

        $this->deliver($claimed);

        $row = $this->breaker($db, $endpoint);
        self::assertSame(['closed', 1], [$row['state'], $this->number($row['consecutive_failures'])]);
    }
}
