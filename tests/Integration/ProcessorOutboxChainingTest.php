<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxProcessorRunner;
use Gajendrarahul\ReliableMessaging\Contracts\OutboxRecorder;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ProcessingContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\Inbox\ScriptedProcessor;
use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;

/** A processor that records an outbox message does it in its own transaction, caused by the inbox message. */
final class ProcessorOutboxChainingTest extends InboxTestCase
{
    #[DataProvider('engines')]
    public function test_a_message_recorded_in_a_processor_is_caused_by_the_inbox_message_and_commits_with_it(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db, ['correlation_id' => 'corr-9']);
        ScriptedProcessor::$behaviour = function (InboxMessage $message, ProcessingContext $context): void {
            $this->application()->make(OutboxRecorder::class)->record(new SampleEvent);
        };

        $this->application()->make(InboxProcessorRunner::class)->process($this->tenant(), $this->claimOneInbox(), 'worker-a');

        $row = (array) $db->table('outbox_messages')->first();
        self::assertSame($id, $row['causation_id']);
        self::assertSame('corr-9', $row['correlation_id']);
        self::assertSame('processed', $this->inboxRow($db, $id)['status']);
    }

    #[DataProvider('engines')]
    public function test_a_failing_processor_leaves_no_outbox_message_behind(string $server): void
    {
        $db = $this->processingDatabase($server);
        $id = $this->insertInboxMessage($db);
        ScriptedProcessor::$behaviour = function (): void {
            $this->application()->make(OutboxRecorder::class)->record(new SampleEvent);

            throw new \RuntimeException('after recording');
        };

        $this->application()->make(InboxProcessorRunner::class)->process($this->tenant(), $this->claimOneInbox(), 'worker-a');

        self::assertSame(0, $db->table('outbox_messages')->count());
        self::assertSame('pending', $this->inboxRow($db, $id)['status']);
    }
}
