<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxLeaseRecovery;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** A worker process dies in the middle of a processor (docs/testing/failure-injection.md, FI-6). */
#[RequiresPhpExtension('posix')]
final class InboxCrashTest extends InboxTestCase
{
    protected function tearDown(): void
    {
        putenv('LRM_INBOX_DIE');
        putenv('LRM_INBOX_HOLD');

        parent::tearDown();
    }

    /** FI-6: the processor's writes were not committed, so they are gone, and the message is processed once. */
    #[DataProvider('engines')]
    public function test_fi6_dying_inside_a_processor_leaves_nothing_behind_and_the_message_is_processed_once(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db, ['payload' => '{"order":7}']);

        putenv('LRM_INBOX_DIE=after-write');
        WorkerProcesses::run(1, 'inbox-work', $server);
        putenv('LRM_INBOX_DIE');

        // The database noticed the dead connection and rolled the processor back.
        self::assertSame(0, $db->table('orders')->count(), 'the order was committed');
        $row = $this->inboxRow($db, $id);
        self::assertSame('processing', $row['status']);
        self::assertEquals(1, $row['attempt_count']);
        self::assertSame([], $this->inboxAttempts($db, $id));

        $db->table('inbox_messages')->where('id', $id)->update(['lease_expires_at' => self::LONG_AGO]);
        $counts = $this->application()->make(InboxLeaseRecovery::class)->recover($this->tenant(), new RecoveryRequest(limit: 10));

        self::assertSame(1, $counts->byTenant()['default']['retried']);
        self::assertSame('pending', $this->inboxRow($db, $id)['status']);
        self::assertSame(['abandoned'], array_column($this->inboxAttempts($db, $id), 'outcome'));

        $db->table('inbox_messages')->where('id', $id)->update(['available_at' => self::LONG_AGO]);
        $result = WorkerProcesses::run(1, 'inbox-work', $server)[0];

        self::assertSame(1, $result['processed'] ?? null, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame('processed', $this->inboxRow($db, $id)['status']);
        self::assertSame([7], array_map(static fn (mixed $id): int => (int) (is_scalar($id) ? $id : 0), $db->table('orders')->pluck('id')->all()));
        self::assertSame(['abandoned', 'processed'], array_column($this->inboxAttempts($db, $id), 'outcome'));
    }
}
