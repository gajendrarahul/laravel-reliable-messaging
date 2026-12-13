<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxProcessorRunner;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxRunReport;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxRunResult;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\LeasedInboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ProcessingContext;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\PermanentProcessingFailure;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageProcessed;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxProcessingFailed;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\NoopProcessor;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\ScriptedProcessor;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;

/** T8 and T9: the processor's writes and the "processed" mark commit together or not at all. */
final class InboxProcessingTransactionTest extends InboxTestCase
{
    private function process(LeasedInboxMessage $leased, string $worker = 'worker-a'): InboxRunReport
    {
        return $this->application()->make(InboxProcessorRunner::class)->process($this->tenant(), $leased, $worker);
    }

    private function orders(Connection $db): int
    {
        return $db->table('orders')->count();
    }

    #[DataProvider('engines')]
    public function test_the_processors_writes_and_the_processed_mark_commit_together(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db, ['payload' => '{"order":7}', 'event_type' => 'invoice.paid', 'correlation_id' => 'corr-1']);
        ScriptedProcessor::$behaviour = function (InboxMessage $message, ProcessingContext $context) use ($db): void {
            $db->table('orders')->insert(['id' => $this->decoded($message->payload)['order']]);
        };

        $report = $this->process($this->claimOneInbox());

        self::assertSame(InboxRunResult::Processed, $report->result);
        self::assertSame(1, $report->attempt);
        self::assertSame(1, $this->orders($db));
        $row = $this->inboxRow($db, $id);
        self::assertSame('processed', $row['status']);
        self::assertNotNull($row['processed_at']);
        self::assertNull($row['lease_token']);
        self::assertEquals(1, $row['attempt_count']);
        $attempts = $this->inboxAttempts($db, $id);
        self::assertCount(1, $attempts);
        self::assertSame('processed', $attempts[0]['outcome']);
        self::assertSame(ScriptedProcessor::class, $attempts[0]['processor']);
        self::assertSame('worker-a', $attempts[0]['worker_id']);
        self::assertSame(0, $db->transactionLevel());
        $events = $this->published(InboxMessageProcessed::class);
        self::assertCount(1, $events);
        self::assertSame($id, $events[0]->inboxMessageId);
        self::assertSame('corr-1', $events[0]->correlationId);
    }

    #[DataProvider('engines')]
    public function test_the_processor_is_told_what_it_needs_to_know(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db, ['payload' => '{"a":1}', 'event_type' => 'invoice.paid', 'correlation_id' => 'corr-1', 'external_id' => 'ext-1']);

        $this->process($this->claimOneInbox());

        [[$message, $context]] = ScriptedProcessor::$calls;
        self::assertSame($id, $message->id);
        self::assertSame('{"a":1}', $message->payload);
        self::assertSame('invoice.paid', $message->eventType);
        self::assertSame('ext-1', $message->externalId);
        self::assertSame(['a' => 1], $message->json());
        self::assertSame(1, $context->attempt());
        self::assertSame('corr-1', $context->correlationId());
        self::assertSame($id, $context->inboxMessageId());
        self::assertSame('lrm', $context->connectionName());
        self::assertSame('default', $context->tenant()->tenantId);
        self::assertSame($id, $context->messageContext()->causationId);
    }

    #[DataProvider('engines')]
    public function test_a_processor_runs_inside_a_transaction_that_holds_the_row(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        $level = null;
        ScriptedProcessor::$behaviour = function () use ($db, &$level): void {
            $level = $db->transactionLevel();
        };

        $this->process($this->claimOneInbox());

        self::assertSame(1, $level);
        self::assertSame('processed', $this->inboxRow($db, $id)['status']);
    }

    #[DataProvider('engines')]
    public function test_a_failure_rolls_back_what_the_processor_wrote_and_schedules_a_retry(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        ScriptedProcessor::$behaviour = function () use ($db): void {
            $db->table('orders')->insert(['id' => 1]);

            throw new \RuntimeException('the ERP is down');
        };

        $report = $this->process($this->claimOneInbox());

        self::assertSame(InboxRunResult::Retry, $report->result);
        self::assertSame(0, $this->orders($db), 'the processor\'s write is gone');
        $row = $this->inboxRow($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertEquals(1, $row['attempt_count']);
        self::assertSame('transient', $row['last_failure_class']);
        self::assertSame('processor_exception', $row['last_failure_code']);
        self::assertNull($row['lease_token']);
        $attempts = $this->inboxAttempts($db, $id);
        self::assertSame('transient_failure', $attempts[0]['outcome']);
        self::assertSame('RuntimeException: the ERP is down', $attempts[0]['error_message']);
        self::assertNotNull($attempts[0]['next_available_at']);
        self::assertSame(0, $db->transactionLevel());
        $failed = $this->published(InboxProcessingFailed::class);
        self::assertCount(1, $failed);
        self::assertNotNull($failed[0]->nextAttemptAt);
        self::assertSame([], $this->published(InboxMessageDeadLettered::class));
    }

    #[DataProvider('engines')]
    public function test_the_message_is_dead_lettered_when_the_attempts_run_out(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db, ['max_attempts' => 1]);
        ScriptedProcessor::$behaviour = static function (): never {
            throw new \RuntimeException('boom');
        };

        $report = $this->process($this->claimOneInbox());

        self::assertSame(InboxRunResult::Dead, $report->result);
        $row = $this->inboxRow($db, $id);
        self::assertSame('dead_lettered', $row['status']);
        self::assertSame('processor_exception', $row['last_failure_code']);
        $dead = $this->published(InboxMessageDeadLettered::class);
        self::assertCount(1, $dead);
        self::assertSame('attempts_exhausted', $dead[0]->reasonCode);
        self::assertNull($this->published(InboxProcessingFailed::class)[0]->nextAttemptAt);
    }

    #[DataProvider('engines')]
    public function test_a_permanent_failure_dead_letters_at_once(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        ScriptedProcessor::$behaviour = function () use ($db): void {
            $db->table('orders')->insert(['id' => 1]);

            throw new PermanentProcessingFailure('unknown customer');
        };

        $report = $this->process($this->claimOneInbox());

        self::assertSame(InboxRunResult::Dead, $report->result);
        self::assertSame(0, $this->orders($db));
        $row = $this->inboxRow($db, $id);
        self::assertSame('dead_lettered', $row['status']);
        self::assertSame('permanent', $row['last_failure_class']);
        self::assertSame('processor_permanent', $row['last_failure_code']);
        self::assertEquals(1, $row['attempt_count']);
        self::assertSame('permanent_failure', $this->inboxAttempts($db, $id)[0]['outcome']);
        self::assertSame('not_retryable', $this->published(InboxMessageDeadLettered::class)[0]->reasonCode);
    }

    #[DataProvider('engines')]
    public function test_a_payload_that_cannot_be_read_is_dead_lettered_at_once(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db, ['payload' => 'not json']);
        ScriptedProcessor::$behaviour = static function (InboxMessage $message): void {
            $message->json();
        };

        $this->process($this->claimOneInbox());

        $row = $this->inboxRow($db, $id);
        self::assertSame('dead_lettered', $row['status']);
        self::assertSame('invalid_payload', $row['last_failure_code']);
    }

    #[DataProvider('engines')]
    public function test_a_deadlock_in_a_processor_is_a_retry_with_its_own_code(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        ScriptedProcessor::$behaviour = static function () use ($server): never {
            $pdo = new \PDOException('deadlock detected');
            $pdo->errorInfo = str_starts_with($server, 'pgsql') ? ['40P01', 7, 'deadlock detected'] : ['40001', 1213, 'Deadlock found'];

            throw new QueryException('lrm', 'update orders set id = 1', [], $pdo);
        };

        $report = $this->process($this->claimOneInbox());

        self::assertSame(InboxRunResult::Retry, $report->result);
        $row = $this->inboxRow($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertSame('db_deadlock', $row['last_failure_code']);
        self::assertSame('transient', $row['last_failure_class']);
    }

    #[DataProvider('engines')]
    public function test_a_processor_that_leaves_a_transaction_open_is_rolled_back_and_dead_lettered(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        ScriptedProcessor::$behaviour = function () use ($db): void {
            $db->beginTransaction();
            $db->table('orders')->insert(['id' => 1]);
        };

        $report = $this->process($this->claimOneInbox());

        self::assertSame(InboxRunResult::Dead, $report->result);
        self::assertSame(0, $db->transactionLevel(), 'nothing is left open');
        self::assertSame(0, $this->orders($db));
        $row = $this->inboxRow($db, $id);
        self::assertSame('dead_lettered', $row['status']);
        self::assertSame('transaction_leak', $row['last_failure_code']);
        self::assertSame('configuration', $row['last_failure_class']);
        self::assertStringContainsString('left the transaction at level 2', $this->text($this->inboxAttempts($db, $id)[0]['error_message']));
    }

    #[DataProvider('engines')]
    public function test_a_processor_that_commits_the_transaction_it_was_given_is_dead_lettered(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        ScriptedProcessor::$behaviour = function () use ($db): void {
            $db->commit();
        };

        $this->process($this->claimOneInbox());

        self::assertSame(0, $db->transactionLevel());
        self::assertSame('transaction_leak', $this->inboxRow($db, $id)['last_failure_code']);
        self::assertSame('dead_lettered', $this->inboxRow($db, $id)['status']);
    }

    #[DataProvider('engines')]
    public function test_a_worker_that_lost_its_lease_never_calls_the_processor(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        $stale = $this->claimOneInbox();
        // The lease expires, and another worker claims the message.
        $db->table('inbox_messages')->where('id', $id)->update(['status' => 'pending', 'lease_token' => null, 'lease_expires_at' => null]);
        $current = $this->claimOneInbox();

        $report = $this->process($stale, 'worker-stale');

        self::assertSame(InboxRunResult::Lost, $report->result);
        self::assertSame([], ScriptedProcessor::$calls);
        $row = $this->inboxRow($db, $id);
        self::assertSame('processing', $row['status']);
        self::assertSame($current->lease->value, $row['lease_token']);
        self::assertEquals(0, $row['attempt_count']);
        self::assertSame([], $this->inboxAttempts($db, $id));
    }

    #[DataProvider('engines')]
    public function test_a_lease_lost_between_the_run_beginning_and_the_lock_means_no_processor_call(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);
        // Recovery takes the message away in that gap.
        $db->table('inbox_messages')->where('id', $id)->update(['status' => 'pending', 'lease_token' => null, 'lease_expires_at' => null, 'attempt_started_at' => null]);

        $locked = $this->application()->make(TransactionRunner::class)
            ->run($this->tenant(), fn () => $this->inbox()->lockForProcessing($this->tenant(), $id, $leased->lease));

        self::assertNull($locked);
        self::assertSame([], ScriptedProcessor::$calls);
    }

    #[DataProvider('engines')]
    public function test_a_message_with_no_processor_is_dead_lettered_by_default(string $server): void
    {
        $db = $this->processingDatabase($server, ['processors' => ['stripe' => ['invoice.paid' => ScriptedProcessor::class]]]);
        $id = $this->insertInboxMessage($db, ['event_type' => 'customer.created']);

        $report = $this->process($this->claimOneInbox());

        self::assertSame(InboxRunResult::Dead, $report->result);
        self::assertSame([], ScriptedProcessor::$calls);
        $row = $this->inboxRow($db, $id);
        self::assertSame('dead_lettered', $row['status']);
        self::assertSame('no_processor', $row['last_failure_code']);
        self::assertSame('configuration', $row['last_failure_class']);
        self::assertSame('permanent_failure', $this->inboxAttempts($db, $id)[0]['outcome']);
    }

    #[DataProvider('engines')]
    public function test_a_message_with_no_processor_can_be_skipped_by_policy(string $server): void
    {
        $db = $this->processingDatabase($server, ['unhandled_event_policy' => 'skip', 'processors' => ['stripe' => ['invoice.paid' => ScriptedProcessor::class]]]);
        $id = $this->insertInboxMessage($db, ['event_type' => 'customer.created']);

        $report = $this->process($this->claimOneInbox());

        self::assertSame(InboxRunResult::Skipped, $report->result);
        $row = $this->inboxRow($db, $id);
        self::assertSame('skipped', $row['status']);
        self::assertNotNull($row['processed_at']);
        self::assertSame('skipped', $this->inboxAttempts($db, $id)[0]['outcome']);
    }

    #[DataProvider('engines')]
    public function test_the_processor_for_the_event_type_wins_over_the_source_fallback(string $server): void
    {
        $db = $this->processingDatabase($server, ['processors' => ['stripe' => [
            'invoice.paid' => ScriptedProcessor::class,
            '*' => NoopProcessor::class,
        ]]]);
        $this->insertInboxMessage($db, ['event_type' => 'invoice.paid']);
        $this->insertInboxMessage($db, ['event_type' => 'other']);

        foreach ($this->claimInbox()->messages as $leased) {
            $this->process($leased);
        }

        self::assertCount(1, ScriptedProcessor::$calls);
        self::assertSame('invoice.paid', ScriptedProcessor::$calls[0][0]->eventType);
        self::assertSame(2, $db->table('inbox_messages')->where('status', 'processed')->count());
    }

    #[DataProvider('engines')]
    public function test_a_secret_in_an_exception_message_is_not_stored(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        ScriptedProcessor::$behaviour = static function (): never {
            throw new \RuntimeException('401 from Authorization: Bearer abcdefghijklmnopqrstuvwxyz0123456789');
        };

        $this->process($this->claimOneInbox());

        $stored = $this->text($this->inboxAttempts($db, $id)[0]['error_message']);
        self::assertStringNotContainsString('abcdefghijklmnopqrstuvwxyz0123456789', $stored);
        self::assertStringStartsWith('RuntimeException: ', $stored);
    }
}
