<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

/** Invariant C4: for each attempt, either the worker or recovery records it. Never both. */
final class RecoveryVsCompletionTest extends DispatchTestCase
{
    private const DELIVERIES = 150;

    #[DataProvider('engines')]
    public function test_each_attempt_is_recorded_exactly_once(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->bulk($db, self::DELIVERIES, $this->insertEndpoint($db));

        $worker = WorkerProcesses::start(1, 'work', $server, '{"batch":10,"sendMs":8,"jitter":true}');
        $recovery = WorkerProcesses::start(1, 'recover-loop', $server);
        $worked = $worker->results()[0];
        $recovered = $recovery->results()[0];

        self::assertArrayNotHasKey('error', $worked, json_encode($worked, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('error', $recovered, json_encode($recovered, JSON_THROW_ON_ERROR));
        self::assertIsArray($worked['results']);

        $delivered = 0;
        $abandoned = 0;

        foreach ($db->table('outbox_deliveries')->pluck('status', 'id') as $id => $status) {
            $outcomes = array_column($this->attempts($db, (string) $id), 'outcome');
            $count = $this->delivery($db, (string) $id)['attempt_count'];
            self::assertCount(is_numeric($count) ? (int) $count : -1, $outcomes, "Delivery {$id}: one record per attempt.");

            if ($status === 'delivered') {
                self::assertSame('delivered', end($outcomes));
                $delivered++;
            } else {
                self::assertSame('pending', $status);
                self::assertSame('abandoned', end($outcomes));
            }

            $abandoned += count(array_keys($outcomes, 'abandoned', true));
        }

        self::assertSame($worked['results']['delivered'] ?? 0, $delivered);
        self::assertSame($worked['results']['stale'] ?? 0, $abandoned, 'Every attempt recovery took was refused to the worker.');
        self::assertGreaterThan(0, $abandoned, 'Recovery never won a race, so this proved nothing.');
        self::assertGreaterThan(0, $delivered, 'The worker never won a race, so this proved nothing.');
    }
}
