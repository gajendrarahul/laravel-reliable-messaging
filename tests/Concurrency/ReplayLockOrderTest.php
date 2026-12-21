<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\DeadLetterTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\DeadlockCounter;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Several operators replay the same dead letters at once, when the order in which the dead letters
 * were dead-lettered is not the order of their ids (as it never is in production: a delivery's id
 * comes from when its message was recorded, and it dead-letters after its retries).
 *
 * A replay locks the rows of a batch with one SELECT ... FOR UPDATE. The database locks them in the
 * order of the index it reads them through, which ORDER BY does not decide, so two replays that read
 * a batch through different indexes could lock the same rows in opposite orders. The server's own
 * deadlock counter is what is read.
 *
 * LRM_TEST_REPLAY_ROUNDS and LRM_TEST_REPLAY_ROWS size the run (defaults 3 and 1000).
 */
final class ReplayLockOrderTest extends DeadLetterTestCase
{
    #[DataProvider('engines')]
    public function test_replays_over_dead_letters_in_any_order_do_not_deadlock(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $rows = (int) (getenv('LRM_TEST_REPLAY_ROWS') ?: 1000);
        $rounds = (int) (getenv('LRM_TEST_REPLAY_ROUNDS') ?: 3);
        $seed = (int) (getenv('LRM_TEST_SEED') ?: random_int(1, 1_000_000));
        mt_srand($seed);
        $ids = $this->deadLetters($db, $rows);
        $before = DeadlockCounter::read($db, $server);

        for ($round = 1; $round <= $rounds; $round++) {
            // Put them all back, each dead-lettered at a time that has nothing to do with its id.
            $times = range(0, $rows - 1);
            shuffle($times);

            foreach ($ids as $position => $id) {
                $db->table('outbox_deliveries')->where('id', $id)->update([
                    'status' => 'dead_lettered', 'replay_count' => 0,
                    'dead_lettered_at' => sprintf('2026-02-01 %02d:%02d:%02d', intdiv($times[$position], 3600), intdiv($times[$position], 60) % 60, $times[$position] % 60),
                ]);
            }

            $results = WorkerProcesses::run(6, 'replay', $server);
            $replayed = [];

            foreach ($results as $result) {
                self::assertArrayNotHasKey('error', $result, "seed {$seed}, round {$round}: ".json_encode($result, JSON_THROW_ON_ERROR));
                self::assertIsArray($result['replayed']);
                array_push($replayed, ...$result['replayed']);
            }

            sort($replayed);
            self::assertSame($ids, $replayed, "seed {$seed}, round {$round}: each is replayed exactly once");
        }

        self::assertSame($before, DeadlockCounter::read($db, $server), "seed {$seed}: the server detected a deadlock");
    }
}
