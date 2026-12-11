<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryCancelled;
use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingEventPublisher;
use PHPUnit\Framework\Attributes\DataProvider;

final class ArchiveCancelsPendingTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_archiving_cancels_pending_deliveries_and_settles_their_messages(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $leaving = $this->createEndpoint('leaving')->id->value;
        $staying = $this->createEndpoint('staying')->id->value;

        // Only for the leaving endpoint: nothing else is outstanding.
        $alone = $this->insertMessage($db);
        $cancelled = $this->insertDelivery($db, $alone, $leaving);
        // Still pending elsewhere.
        $shared = $this->insertMessage($db);
        $this->insertDelivery($db, $shared, $leaving);
        $this->insertDelivery($db, $shared, $staying);
        // Being sent right now: it is left to finish.
        $sending = $this->insertMessage($db);
        $inFlight = $this->insertDelivery($db, $sending, $leaving, [
            'status' => 'in_flight',
            'lease_token' => '00000000-0000-4000-8000-000000000001',
            'lease_expires_at' => '2030-01-01 00:00:00',
        ]);

        $events = new RecordingEventPublisher;
        $this->application()->instance(EventPublisher::class, $events);
        $created = $this->endpoints()->find($this->tenant(), new EndpointId($leaving));
        self::assertNotNull($created);

        $this->endpoints()->archive($this->tenant(), $created->id, 'user:1', 'gone');

        self::assertSame('cancelled', $db->table('outbox_deliveries')->where('id', $cancelled)->value('status'));
        self::assertSame('in_flight', $db->table('outbox_deliveries')->where('id', $inFlight)->value('status'));
        self::assertSame('completed', $db->table('outbox_messages')->where('id', $alone)->value('status'));
        self::assertSame('pending', $db->table('outbox_messages')->where('id', $shared)->value('status'));
        self::assertSame('pending', $db->table('outbox_messages')->where('id', $sending)->value('status'));
        self::assertSame(1, $db->table('outbox_deliveries')->where('status', 'pending')->count());

        $announced = array_values(array_filter($events->published, static fn (object $e): bool => $e instanceof DeliveryCancelled));
        self::assertCount(2, $announced);
    }
}
