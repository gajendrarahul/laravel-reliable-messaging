<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

/** Invariant C1: no delivery is ever held by two workers. */
final class ClaimExclusivityTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_eight_workers_share_out_two_thousand_deliveries_without_overlap(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $ids = $this->bulk($db, 2000, $this->insertEndpoint($db));

        $results = WorkerProcesses::run(8, 'claim-loop', $server, '{"batch":25}');

        $claimed = [];
        $busy = 0;

        foreach ($results as $result) {
            self::assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
            self::assertIsArray($result['claimed']);
            $busy += $result['claimed'] === [] ? 0 : 1;
            array_push($claimed, ...$result['claimed']);
        }

        self::assertGreaterThan(1, $busy, 'The workers did not overlap in time, so this proved nothing.');
        self::assertCount(2000, $claimed);
        sort($claimed);
        sort($ids);
        self::assertSame($ids, $claimed);
        self::assertSame(2000, $db->table('outbox_deliveries')->where('status', 'in_flight')->count());
    }
}
