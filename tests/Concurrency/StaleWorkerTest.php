<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryResult;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

/** Invariant C3: a worker that lost its lease cannot overwrite what happened next. */
final class StaleWorkerTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_a_slow_worker_cannot_change_a_delivery_that_was_taken_from_it(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $slow = WorkerProcesses::start(1, 'work', $server, '{"hold":true}');
        $slow->waitForFile('sending');

        // Its lease runs out mid-send; the delivery is recovered and claimed by another.
        $this->expireLease($db, $id);
        $this->recover();
        $this->makeDue($db, $id);
        $second = $this->claimOne();
        $stale = [];
        $before = [];
        $after = [];

        // The slow worker reports back while the second one is still sending, so
        // the delivery is in flight again: only the lease token tells them apart.
        // (Asserting in here would be caught by the pipeline.)
        $this->transport->using(function () use ($db, $id, $slow, &$stale, &$before, &$after): null {
            $before = $this->delivery($db, $id);
            $slow->createFile('release');
            $stale = $slow->results()[0];
            $after = $this->delivery($db, $id);

            return null;
        });

        $report = $this->deliver($second, 'worker-b');

        self::assertSame(['stale' => 1], $stale['results'] ?? $stale);
        self::assertSame($before, $after, 'The stale result changed the delivery.');
        self::assertSame(DeliveryResult::Delivered, $report->result);
        self::assertSame('delivered', $this->delivery($db, $id)['status']);
        self::assertSame(['abandoned', 'delivered'], array_column($this->attempts($db, $id), 'outcome'));
    }
}
