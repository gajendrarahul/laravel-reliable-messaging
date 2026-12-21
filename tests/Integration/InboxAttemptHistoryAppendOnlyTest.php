<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxDeadLetterManager;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxLeaseRecovery;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxProcessorRunner;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\LeasedInboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\PermanentProcessingFailure;
use Gajendrarahul\ReliableMessaging\Tests\Support\AppendOnlyTables;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\ScriptedProcessor;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** S3 for the inbox: processed, retried, dead-lettered, replayed and abandoned runs only add attempt rows. */
final class InboxAttemptHistoryAppendOnlyTest extends InboxTestCase
{
    private const TABLES = ['inbox_attempts'];

    /**
     * @return array<string, array<string, mixed>>
     */
    private function history(Connection $db): array
    {
        $rows = [];

        foreach ($db->table('inbox_attempts')->orderBy('id')->get() as $row) {
            $columns = [];

            foreach ((array) $row as $column => $value) {
                $columns[(string) $column] = $value;
            }

            $rows[$this->text($columns['id'])] = $columns;
        }

        return $rows;
    }

    /**
     * @param  array<string, array<string, mixed>>  $before
     * @return array<string, array<string, mixed>>
     */
    private function onlyAdded(Connection $db, array $before, string $step): array
    {
        $after = $this->history($db);

        foreach ($before as $id => $row) {
            self::assertArrayHasKey($id, $after, "{$step}: an attempt row was removed");
            self::assertEquals($row, $after[$id], "{$step}: an attempt row was changed");
        }

        return $after;
    }

    private function process(LeasedInboxMessage $leased): void
    {
        $this->application()->make(InboxProcessorRunner::class)->process($this->tenant(), $leased, 'worker-a');
    }

    #[DataProvider('engines')]
    public function test_every_way_an_inbox_message_ends_only_adds_attempt_rows(string $server): void
    {
        $db = $this->processingDatabase($server);
        AppendOnlyTables::install($db, $server, self::TABLES);
        $history = [];

        // Processed at once.
        $this->insertInboxMessage($db);
        ScriptedProcessor::$behaviour = static fn (): null => null;
        $this->process($this->claimOneInbox());
        $history = $this->onlyAdded($db, $history, 'processed');
        self::assertCount(1, $history);

        // A failure, a retry that succeeds.
        $retried = $this->insertInboxMessage($db, ['max_attempts' => 3]);
        ScriptedProcessor::$behaviour = static function (): never {
            throw new \RuntimeException('processor broke');
        };
        $this->process($this->claimOneInbox());
        $history = $this->onlyAdded($db, $history, 'failed');
        $db->table('inbox_messages')->where('id', $retried)->update(['available_at' => self::LONG_AGO]);
        ScriptedProcessor::$behaviour = static fn (): null => null;
        $this->process($this->claimOneInbox());
        $history = $this->onlyAdded($db, $history, 'retried');
        self::assertCount(2, $this->inboxAttempts($db, $retried));

        // A permanent failure, then a replay and a run.
        $dead = $this->insertInboxMessage($db);
        ScriptedProcessor::$behaviour = static function (): never {
            throw new PermanentProcessingFailure('unknown customer');
        };
        $this->process($this->claimOneInbox());
        $history = $this->onlyAdded($db, $history, 'dead-lettered');
        self::assertSame('dead_lettered', $this->inboxRow($db, $dead)['status']);
        $this->application()->make(InboxDeadLetterManager::class)->replay($this->tenant(), [$dead], 'user:7', 'fixed', 2);
        $history = $this->onlyAdded($db, $history, 'replayed');
        ScriptedProcessor::$behaviour = static fn (): null => null;
        $this->process($this->claimOneInbox());
        $history = $this->onlyAdded($db, $history, 'processed after replay');
        self::assertEquals([1, 2], array_column($this->inboxAttempts($db, $dead), 'attempt_number'));

        // A worker that began a run and died.
        $abandoned = $this->insertInboxMessage($db, ['max_attempts' => 3]);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $abandoned, $leased->lease, 60);
        $db->table('inbox_messages')->where('id', $abandoned)->update(['lease_expires_at' => self::LONG_AGO]);
        $this->application()->make(InboxLeaseRecovery::class)->recover($this->tenant(), new RecoveryRequest(100));
        $history = $this->onlyAdded($db, $history, 'abandoned');
        self::assertSame(['abandoned'], array_column($this->inboxAttempts($db, $abandoned), 'outcome'));
    }
}
