<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Tests\Support\RetentionTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

final class CrashDuringPruneTest extends RetentionTestCase
{
    #[DataProvider('engines')]
    public function test_a_killed_prune_leaves_no_message_half_deleted(string $server): void
    {
        $db = $this->dispatchDatabase($server);

        for ($i = 0; $i < 10; $i++) {
            $this->finished($db);
        }

        // Killed in the second chunk, after its attempts and deliveries were deleted.
        WorkerProcesses::run(1, 'prune', $server, '{"chunk":4,"dieAtDelete":2}');

        // The first chunk is gone whole; the second is back, whole.
        self::assertSame(
            [6, 6, 6],
            [$db->table('outbox_messages')->count(), $db->table('outbox_deliveries')->count(), $db->table('outbox_attempts')->count()],
        );

        $this->artisanCommand('outbox:prune', []);

        self::assertSame([], $this->messagesLeft($db));
    }
}
