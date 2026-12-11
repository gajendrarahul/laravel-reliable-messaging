<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\WakeupNotifier;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageRecorded;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingEventPublisher;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingWakeupNotifier;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

final class MessageRecordedAfterCommitTest extends RecordingTestCase
{
    #[DataProvider('engines')]
    public function test_the_event_and_wake_up_happen_only_after_the_outermost_commit(string $server): void
    {
        $db = $this->recordingDatabase($server);
        [$events, $wakeup] = $this->spies();

        $recorded = $db->transaction(function () use ($db, $events, $wakeup) {
            $recorded = $db->transaction(fn () => $this->recorder()->record(new SampleEvent));

            self::assertSame([], $events->published);
            self::assertSame([], $wakeup->notified);

            return $recorded;
        });

        self::assertSame(['default'], $wakeup->notified);
        self::assertCount(1, $events->published);
        $event = $events->published[0];
        self::assertInstanceOf(MessageRecorded::class, $event);
        self::assertSame($recorded->messageId, $event->messageId);
        self::assertSame('default', $event->tenantId);
        self::assertSame('order.placed', $event->eventType);
        self::assertSame(0, $event->deliveryCount);
        self::assertFalse($event->duplicate);
        self::assertNotNull($event->correlationId);
    }

    #[DataProvider('engines')]
    public function test_a_duplicate_is_announced_as_one_and_wakes_nobody(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $this->recordInTransaction($db, new SampleEvent(idempotencyKey: 'k'));
        [$events, $wakeup] = $this->spies();

        $this->recordInTransaction($db, new SampleEvent(idempotencyKey: 'k'));

        $event = $events->published[0] ?? null;
        self::assertInstanceOf(MessageRecorded::class, $event);
        self::assertTrue($event->duplicate);
        self::assertSame([], $wakeup->notified);
    }

    #[DataProvider('engines')]
    public function test_a_failing_wake_up_or_listener_does_not_disturb_the_commit(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $wakeup = new RecordingWakeupNotifier;
        $wakeup->fail = true;
        $this->application()->instance(WakeupNotifier::class, $wakeup);
        Event::listen(MessageRecorded::class, static fn () => throw new \RuntimeException('listener bug'));

        $this->recordInTransaction($db, new SampleEvent);

        self::assertSame(['default'], $wakeup->notified);
        self::assertSame(1, $db->table('outbox_messages')->count());
    }

    /**
     * @return array{RecordingEventPublisher, RecordingWakeupNotifier}
     */
    private function spies(): array
    {
        $events = new RecordingEventPublisher;
        $wakeup = new RecordingWakeupNotifier;
        $this->application()->instance(EventPublisher::class, $events);
        $this->application()->instance(WakeupNotifier::class, $wakeup);
        // The recorder keeps what it was built with.
        $this->application()->forgetScopedInstances();

        return [$events, $wakeup];
    }
}
