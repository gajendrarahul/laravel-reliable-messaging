<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Contracts\DeliveryPlanner;
use Gajendrarahul\ReliableMessaging\Tests\Support\AfterPlanning;
use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

/** An endpoint is archived while a message for it is being recorded. */
final class ArchiveDuringRecordingTest extends EndpointTestCase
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
     * The documented remedy is that sending checks for an archived endpoint and
     * cancels (message-lifecycle.md, section 2), which Phase 5 builds.
     */
    #[DataProvider('engines')]
    public function test_an_archive_between_planning_and_insert_leaves_a_delivery_for_the_sender_to_cancel(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $endpoint = $this->createEndpoint()->id->value;
        $planner = $this->application()->make(DeliveryPlanner::class);
        $this->application()->instance(DeliveryPlanner::class, new AfterPlanning($planner, function () use ($server, $endpoint): void {
            self::assertSame([['archived' => true]], WorkerProcesses::run(1, 'archive', $server, $endpoint));
        }));

        $this->recordInTransaction($db, new SampleEvent);

        self::assertSame(['pending'], $db->table('outbox_deliveries')->pluck('status')->all());
        self::assertNotNull($db->table('webhook_endpoints')->where('id', $endpoint)->value('archived_at'));
    }
}
