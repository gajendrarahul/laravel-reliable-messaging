<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxProcessorRunner;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\LeasedInboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\PermanentProcessingFailure;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageProcessed;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageSkipped;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxProcessingFailed;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\ScriptedProcessor;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** The inbox half of the event audit: once each, and after the transaction that caused them committed. */
final class InboxEventsAfterCommitTest extends InboxTestCase
{
    /** @var array<class-string, list<int>> */
    private array $levels = [];

    private function watch(Connection $db): void
    {
        $this->events->onPublish = function (object $event) use ($db): void {
            $this->levels[$event::class][] = $db->transactionLevel();
        };
    }

    private function process(LeasedInboxMessage $leased): void
    {
        $this->application()->make(InboxProcessorRunner::class)->process($this->tenant(), $leased, 'worker-a');
    }

    #[DataProvider('engines')]
    public function test_processed_failed_and_dead_lettered_events_fire_once_each_after_commit(string $server): void
    {
        $db = $this->processingDatabase($server);
        $this->watch($db);

        $this->insertInboxMessage($db);
        ScriptedProcessor::$behaviour = static fn (): null => null;
        $this->process($this->claimOneInbox());

        $this->insertInboxMessage($db);
        ScriptedProcessor::$behaviour = static function (): never {
            throw new \RuntimeException('processor broke');
        };
        $this->process($this->claimOneInbox());

        $this->insertInboxMessage($db);
        ScriptedProcessor::$behaviour = static function (): never {
            throw new PermanentProcessingFailure('unknown customer');
        };
        $this->process($this->claimOneInbox());

        self::assertSame([0], $this->levels[InboxMessageProcessed::class] ?? []);
        self::assertSame([0, 0], $this->levels[InboxProcessingFailed::class] ?? []);
        self::assertSame([0], $this->levels[InboxMessageDeadLettered::class] ?? []);
    }

    #[DataProvider('engines')]
    public function test_a_skipped_message_publishes_its_event_once_after_commit(string $server): void
    {
        $db = $this->processingDatabase($server, ['unhandled_event_policy' => 'skip', 'processors' => ['stripe' => ['invoice.paid' => ScriptedProcessor::class]]]);
        $this->watch($db);
        $this->insertInboxMessage($db, ['event_type' => 'customer.created']);

        $this->process($this->claimOneInbox());

        self::assertSame([0], $this->levels[InboxMessageSkipped::class] ?? []);
    }
}
