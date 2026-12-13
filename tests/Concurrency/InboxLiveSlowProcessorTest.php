<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

/** A processor that runs longer than its lease is not taken from it while it is alive (lease-management.md). */
final class InboxLiveSlowProcessorTest extends InboxTestCase
{
    protected function tearDown(): void
    {
        putenv('LRM_INBOX_HOLD');

        parent::tearDown();
    }

    #[DataProvider('engines')]
    public function test_recovery_leaves_a_live_slow_processor_alone_and_it_still_commits(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db, ['payload' => '{"order":1}']);

        putenv('LRM_INBOX_HOLD=1');
        $slow = WorkerProcesses::start(1, 'inbox-work', $server, '{"lease":1}');
        putenv('LRM_INBOX_HOLD');
        $slow->waitForFile('in-processor');

        // Its lease (one second) runs out, but it is alive and holds the row.
        sleep(2);
        $recovery = WorkerProcesses::run(1, 'inbox-recover', $server)[0];
        $other = WorkerProcesses::run(1, 'inbox-work', $server)[0];

        self::assertArrayNotHasKey('error', $recovery, json_encode($recovery, JSON_THROW_ON_ERROR));
        self::assertSame([], array_filter($recovery), 'recovery took the message');
        self::assertSame(0, $other['processed'] ?? null, 'a second worker took the message');
        self::assertSame('processing', $this->inboxRow($db, $id)['status']);

        $slow->createFile('release');
        $result = $slow->results()[0];

        self::assertSame(1, $result['processed'] ?? null, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame('processed', $this->inboxRow($db, $id)['status']);
        self::assertSame(1, $db->table('orders')->count());
        self::assertSame(['processed'], array_column($this->inboxAttempts($db, $id), 'outcome'));
    }
}
