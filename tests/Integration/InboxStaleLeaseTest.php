<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryCounts;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxLeaseRecovery;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxProcessorRunner;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxRunResult;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxProcessingFailed;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\ScriptedProcessor;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** FI-7 and the recovery of a worker that died: the message is taken back, and nobody processes it twice. */
final class InboxStaleLeaseTest extends InboxTestCase
{
    private function recover(?RecoveryRequest $request = null): RecoveryCounts
    {
        return $this->application()->make(InboxLeaseRecovery::class)->recover($this->tenant(), $request ?? new RecoveryRequest(100));
    }

    private function expire(Connection $db, string $id): void
    {
        $db->table('inbox_messages')->where('id', $id)->update(['lease_expires_at' => self::LONG_AGO]);
    }

    #[DataProvider('engines')]
    public function test_an_expired_lease_with_no_run_begun_is_given_back_without_using_a_run(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        $this->claimOneInbox();
        $this->expire($db, $id);

        $counts = $this->recover();

        self::assertSame(1, $counts->total(RecoveryCounts::RELEASED));
        $row = $this->inboxRow($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertNull($row['lease_token']);
        self::assertEquals(0, $row['attempt_count']);
        self::assertSame([], $this->inboxAttempts($db, $id));
        self::assertCount(1, $this->claimInbox()->messages);
    }

    #[DataProvider('engines')]
    public function test_an_expired_lease_with_a_run_begun_is_recorded_as_abandoned_and_retried(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db, ['max_attempts' => 3]);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);
        $this->expire($db, $id);

        $counts = $this->recover();

        self::assertSame(1, $counts->total(RecoveryCounts::RETRIED));
        $row = $this->inboxRow($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertEquals(1, $row['attempt_count']);
        self::assertSame('lease_expired', $row['last_failure_code']);
        $attempts = $this->inboxAttempts($db, $id);
        self::assertSame('abandoned', $attempts[0]['outcome']);
        self::assertSame('worker-a', $attempts[0]['worker_id']);
        self::assertSame('lease_expired', $attempts[0]['failure_code']);
        self::assertCount(1, $this->published(InboxProcessingFailed::class));
    }

    #[DataProvider('engines')]
    public function test_a_message_that_has_used_its_last_run_is_dead_lettered(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db, ['max_attempts' => 1]);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);
        $this->expire($db, $id);

        $counts = $this->recover();

        self::assertSame(1, $counts->total(RecoveryCounts::DEAD));
        self::assertSame('dead_lettered', $this->inboxRow($db, $id)['status']);
        self::assertSame('attempts_exhausted', $this->published(InboxMessageDeadLettered::class)[0]->reasonCode);
    }

    #[DataProvider('engines')]
    public function test_a_live_lease_is_left_alone(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);

        self::assertTrue($this->recover()->isEmpty());
        self::assertSame('processing', $this->inboxRow($db, $id)['status']);
    }

    #[DataProvider('engines')]
    public function test_a_dry_run_changes_nothing(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        $this->claimOneInbox();
        $this->expire($db, $id);

        $counts = $this->recover(new RecoveryRequest(100, dryRun: true));

        self::assertSame(1, $counts->total(RecoveryCounts::RELEASED));
        self::assertSame('processing', $this->inboxRow($db, $id)['status']);
    }

    #[DataProvider('engines')]
    public function test_a_manual_recovery_is_audited(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        $this->claimOneInbox();
        $this->expire($db, $id);

        $this->recover(new RecoveryRequest(100, actor: 'cli:ops'));

        $entry = $db->table('messaging_audit_log')->where('subject_id', $id)->first();
        self::assertNotNull($entry);
        self::assertSame('lease.recovered_manually', ((array) $entry)['action']);
        self::assertSame('inbox_message', ((array) $entry)['subject_type']);
    }

    /** The processor of a slow worker is still inside its transaction: its row lock keeps recovery away. */
    #[DataProvider('engines')]
    public function test_a_message_whose_transaction_is_still_running_is_not_taken(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);
        $this->expire($db, $id);
        $this->defineConnection('lrm_other', TestServers::connection($server));
        $scope = new TenantContext('default', 'lrm_other');

        $counts = null;
        $db->transaction(function () use ($db, $id, $scope, &$counts): void {
            $db->table('inbox_messages')->where('id', $id)->lockForUpdate()->get();
            $recovery = $this->application()->make(InboxLeaseRecovery::class);
            $counts = $recovery->recover($scope, new RecoveryRequest(100));
        });

        self::assertInstanceOf(RecoveryCounts::class, $counts);
        self::assertTrue($counts->isEmpty());
        self::assertSame('processing', $this->inboxRow($db, $id)['status']);
    }

    #[DataProvider('engines')]
    public function test_a_worker_that_wakes_up_after_recovery_cannot_process_the_message(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        $slow = $this->claimOneInbox();
        $this->expire($db, $id);
        $this->recover();
        $fresh = $this->claimOneInbox();

        $late = $this->application()->make(InboxProcessorRunner::class)->process($this->tenant(), $slow, 'worker-slow');

        self::assertSame(InboxRunResult::Lost, $late->result);
        self::assertSame([], ScriptedProcessor::$calls);
        $on = $this->application()->make(InboxProcessorRunner::class)->process($this->tenant(), $fresh, 'worker-fresh');
        self::assertSame(InboxRunResult::Processed, $on->result);
        self::assertCount(1, ScriptedProcessor::$calls);
    }
}
