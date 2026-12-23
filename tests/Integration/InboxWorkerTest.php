<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopSignal;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerSummary;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxWorker;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ProcessingContext;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageProcessed;
use Gajendrarahul\ReliableMessaging\Events\Worker\WorkerStopping;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\ScriptedProcessor;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

final class InboxWorkerTest extends InboxTestCase
{
    private function work(?WorkerOptions $options = null, ?StopSignal $stop = null): WorkerSummary
    {
        return $this->application()->make(InboxWorker::class)->run(
            // PHPUnit itself uses more than the default memory limit.
            $options ?? new WorkerOptions(memoryMb: 4096, stopWhenEmpty: true),
            $stop ?? new StopSignal,
        );
    }

    #[DataProvider('engines')]
    public function test_a_worker_processes_everything_that_is_due_and_stops_when_empty(string $server): void
    {
        $db = $this->processingDatabase($server);

        for ($i = 0; $i < 7; $i++) {
            $this->insertInboxMessage($db, ['available_at' => sprintf('2026-01-01 00:00:%02d', $i), 'event_type' => 'a']);
        }
        $this->insertInboxMessage($db, ['available_at' => '2099-01-01 00:00:00']);

        $summary = $this->work(new WorkerOptions(batch: 3, memoryMb: 4096, stopWhenEmpty: true));

        self::assertSame('empty', $summary->reason);
        self::assertSame(7, $summary->processed);
        self::assertSame(['processed' => 7], $summary->results);
        self::assertSame(7, $db->table('inbox_messages')->where('status', 'processed')->count());
        self::assertSame(1, $db->table('inbox_messages')->where('status', 'pending')->count());
        self::assertSame('empty', $this->published(WorkerStopping::class)[0]->reason);
        self::assertSame('inbound', $this->published(WorkerStopping::class)[0]->direction);
    }

    #[DataProvider('engines')]
    public function test_messages_are_processed_in_the_order_they_became_due(string $server): void
    {
        $db = $this->processingDatabase($server);
        $second = $this->insertInboxMessage($db, ['available_at' => '2026-01-01 00:00:02']);
        $first = $this->insertInboxMessage($db, ['available_at' => '2026-01-01 00:00:01']);
        $order = [];
        ScriptedProcessor::$behaviour = static function (InboxMessage $message) use (&$order): void {
            $order[] = $message->id;
        };

        $this->work(new WorkerOptions(batch: 1, memoryMb: 4096, stopWhenEmpty: true));

        self::assertSame([$first, $second], $order);
    }

    #[DataProvider('engines')]
    public function test_max_jobs_is_never_overshot(string $server): void
    {
        $db = $this->processingDatabase($server);

        for ($i = 0; $i < 5; $i++) {
            $this->insertInboxMessage($db);
        }

        $summary = $this->work(new WorkerOptions(batch: 3, maxJobs: 4, memoryMb: 4096));

        self::assertSame('max_jobs', $summary->reason);
        self::assertSame(4, $summary->processed);
        self::assertSame(1, $db->table('inbox_messages')->where('status', 'pending')->count());
    }

    #[DataProvider('engines')]
    public function test_a_worker_can_be_limited_to_some_sources(string $server): void
    {
        $db = $this->processingDatabase($server, ['sources' => [
            'stripe' => ['verifier' => 'standard_webhooks_v1', 'secrets' => ['whsec_x'], 'idempotency' => ['strategy' => 'header', 'header' => 'webhook-id']],
            'github' => ['verifier' => 'standard_webhooks_v1', 'secrets' => ['whsec_x'], 'idempotency' => ['strategy' => 'header', 'header' => 'webhook-id']],
        ], 'processors' => ['stripe' => ['*' => ScriptedProcessor::class], 'github' => ['*' => ScriptedProcessor::class]]]);
        $stripe = $this->insertInboxMessage($db, ['source' => 'stripe']);
        $github = $this->insertInboxMessage($db, ['source' => 'github']);

        $summary = $this->work(new WorkerOptions(memoryMb: 4096, stopWhenEmpty: true, sources: ['github']));

        self::assertSame(1, $summary->processed);
        self::assertSame('processed', $db->table('inbox_messages')->where('id', $github)->value('status'));
        self::assertSame('pending', $db->table('inbox_messages')->where('id', $stripe)->value('status'));
    }

    #[DataProvider('engines')]
    public function test_a_stop_request_gives_back_the_claimed_messages_that_were_not_started(string $server): void
    {
        $db = $this->processingDatabase($server);

        for ($i = 0; $i < 4; $i++) {
            $this->insertInboxMessage($db, ['available_at' => sprintf('2026-01-01 00:00:%02d', $i)]);
        }
        $stop = new StopSignal;
        ScriptedProcessor::$behaviour = static function () use ($stop): void {
            $stop->request();
        };

        $summary = $this->work(new WorkerOptions(batch: 4, memoryMb: 4096), $stop);

        self::assertSame('signal', $summary->reason);
        self::assertSame(1, $summary->processed, 'the one that was running finished');
        self::assertSame(3, $db->table('inbox_messages')->where('status', 'pending')->count());
        self::assertSame(0, $db->table('inbox_messages')->where('status', 'processing')->count(), 'nothing is held');
        self::assertSame(0, $db->table('inbox_messages')->whereNotNull('lease_token')->count());
        self::assertEquals(0, $db->table('inbox_messages')->where('status', 'pending')->max('attempt_count'), 'no run was used');
    }

    #[DataProvider('engines')]
    public function test_a_failing_message_is_retried_and_then_dead_lettered_while_others_go_on(string $server): void
    {
        $db = $this->processingDatabase($server);
        $bad = $this->insertInboxMessage($db, ['max_attempts' => 2, 'event_type' => 'bad']);
        $good = $this->insertInboxMessage($db, ['event_type' => 'good']);
        ScriptedProcessor::$behaviour = static function (InboxMessage $message): void {
            if ($message->eventType === 'bad') {
                throw new \RuntimeException('nope');
            }
        };

        $first = $this->work();
        // The retry is due later; make it due now.
        $db->table('inbox_messages')->where('id', $bad)->update(['available_at' => self::LONG_AGO]);
        $second = $this->work();

        self::assertEquals(['processed' => 1, 'retry' => 1], $first->results);
        self::assertSame(['dead' => 1], $second->results);
        self::assertSame('processed', $db->table('inbox_messages')->where('id', $good)->value('status'));
        self::assertSame('dead_lettered', $db->table('inbox_messages')->where('id', $bad)->value('status'));
        self::assertCount(2, $this->inboxAttempts($db, $bad));
    }

    #[DataProvider('engines')]
    public function test_a_worker_takes_back_what_a_dead_worker_left_before_claiming(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        $leased = $this->claimOneInbox();
        $this->inbox()->beginAttempt($this->tenant(), $id, $leased->lease, 60);
        $db->table('inbox_messages')->where('id', $id)->update(['lease_expires_at' => self::LONG_AGO]);
        // The dead worker's retry is due at once for the test.
        $this->work(new WorkerOptions(memoryMb: 4096, stopWhenEmpty: true));
        $db->table('inbox_messages')->where('id', $id)->update(['available_at' => self::LONG_AGO]);
        $summary = $this->work(new WorkerOptions(memoryMb: 4096, stopWhenEmpty: true));

        self::assertSame(1, $summary->processed);
        self::assertSame('processed', $this->inboxRow($db, $id)['status']);
        self::assertSame(['abandoned', 'processed'], array_column($this->inboxAttempts($db, $id), 'outcome'));
        self::assertEquals(2, $this->inboxRow($db, $id)['attempt_count']);
    }

    #[DataProvider('engines')]
    public function test_the_context_tells_the_attempt_number_of_a_retry(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        $seen = [];
        ScriptedProcessor::$behaviour = static function (InboxMessage $message, ProcessingContext $context) use (&$seen): void {
            $seen[] = $context->attempt();

            if (count($seen) === 1) {
                throw new \RuntimeException('first time');
            }
        };

        $this->work();
        $db->table('inbox_messages')->where('id', $id)->update(['available_at' => self::LONG_AGO]);
        $this->work();

        self::assertSame([1, 2], $seen);
    }

    #[DataProvider('engines')]
    public function test_a_listener_that_leaves_a_transaction_open_does_not_affect_the_next_message(string $server): void
    {
        $db = $this->processingDatabase($server);
        $this->application()->forgetInstance(EventPublisher::class);
        Event::listen(InboxMessageProcessed::class, static function () use ($db): void {
            $db->beginTransaction();
        });

        for ($i = 0; $i < 3; $i++) {
            $this->insertInboxMessage($db, ['available_at' => sprintf('2026-01-01 00:00:%02d', $i), 'event_type' => 'a']);
        }

        $summary = $this->work();

        self::assertSame(['processed' => 3], $summary->results);
        self::assertSame(0, $db->transactionLevel());
        self::assertSame(3, $db->table('inbox_messages')->where('status', 'processed')->where('attempt_count', 1)->count());
    }
}
