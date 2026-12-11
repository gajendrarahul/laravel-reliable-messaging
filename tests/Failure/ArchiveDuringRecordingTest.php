<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Contracts\DeliveryPlanner;
use Gajendrarahul\ReliableMessaging\Tests\Support\AfterPlanning;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

/** An endpoint is archived while a message for it is being recorded. */
final class ArchiveDuringRecordingTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_an_archive_waits_for_an_open_recording_and_then_cancels_its_delivery(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $endpoint = $this->createEndpoint()->id->value;

        $db->beginTransaction();
        $recorded = $this->recorder()->record(new SampleEvent);
        $archive = WorkerProcesses::start(1, 'archive', $server, $endpoint);
        // Long enough to reach the endpoint's lock.
        usleep(750_000);
        self::assertTrue($archive->isRunning(), 'The archive must wait while the recording is uncommitted.');
        $db->commit();

        self::assertSame([['archived' => true]], $archive->results());
        self::assertSame(['cancelled'], $db->table('outbox_deliveries')->pluck('status')->all());
        self::assertSame('completed', $db->table('outbox_messages')->where('id', $recorded->messageId)->value('status'));
    }

    /**
     * The one ordering that leaves a pending delivery behind: the archive commits
     * after planning has read the endpoint and before the delivery is inserted.
     * The worker checks for an archived endpoint before sending, and cancels
     * (message-lifecycle.md, section 2).
     */
    #[DataProvider('engines')]
    public function test_an_archive_between_planning_and_insert_leaves_a_delivery_that_the_worker_cancels(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $endpoint = $this->createEndpoint()->id->value;
        $planner = $this->application()->make(DeliveryPlanner::class);
        $this->application()->instance(DeliveryPlanner::class, new AfterPlanning($planner, function () use ($server, $endpoint): void {
            self::assertSame([['archived' => true]], WorkerProcesses::run(1, 'archive', $server, $endpoint));
        }));

        $this->recordInTransaction($db, new SampleEvent);

        self::assertSame(['pending'], $db->table('outbox_deliveries')->pluck('status')->all());
        self::assertNotNull($db->table('webhook_endpoints')->where('id', $endpoint)->value('archived_at'));

        $this->work();

        self::assertSame(['cancelled'], $db->table('outbox_deliveries')->pluck('status')->all());
        self::assertSame(['completed'], $db->table('outbox_messages')->pluck('status')->all());
        self::assertSame([], $this->transport->requests());
    }
}
