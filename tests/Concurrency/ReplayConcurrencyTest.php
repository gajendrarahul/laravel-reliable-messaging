<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\DeadLetterTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

/** Several operators replaying the same dead letters at once. */
final class ReplayConcurrencyTest extends DeadLetterTestCase
{
    #[DataProvider('engines')]
    public function test_each_dead_letter_is_replayed_exactly_once(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $ids = $this->deadLetters($db, 300);

        $results = WorkerProcesses::run(3, 'replay', $server);

        $replayed = [];

        foreach ($results as $result) {
            self::assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
            self::assertIsArray($result['replayed']);
            array_push($replayed, ...$result['replayed']);
        }

        sort($replayed);
        self::assertSame($ids, $replayed);
        self::assertSame(300, $db->table('outbox_deliveries')->where('status', 'pending')->where('replay_count', 1)->count());
        self::assertCount(300, $this->audited($db, 'delivery.replayed'));
    }
}
