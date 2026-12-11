<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Tests\Support\DeadLetterTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

final class CrashDuringReplayTest extends DeadLetterTestCase
{
    #[DataProvider('engines')]
    public function test_a_killed_replay_leaves_each_batch_done_or_untouched(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $ids = $this->deadLetters($db, 250);

        // Killed half way through the second batch of 100.
        WorkerProcesses::run(1, 'replay', $server, '{"dieAtAudit":150}');

        self::assertSame(100, $db->table('outbox_deliveries')->where('status', 'pending')->count());
        self::assertSame(100, $db->table('outbox_messages')->where('status', 'pending')->count());
        self::assertSame(150, $db->table('outbox_deliveries')->where('status', 'dead_lettered')->where('replay_count', 0)->count());
        self::assertCount(100, $this->audited($db, 'delivery.replayed'));

        // Running it again finishes the job.
        $result = $this->manager()->replayOutbound($this->tenant(), new DeadLetterFilter, 'user:7', 'again');

        self::assertSame(array_slice($ids, 100), $this->values($result->replayed));
    }
}
