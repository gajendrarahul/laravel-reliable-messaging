<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\WakeupNotifier;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingEventPublisher;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingWakeupNotifier;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;

final class RollbackTest extends RecordingTestCase
{
    #[DataProvider('engines')]
    public function test_a_failure_after_recording_leaves_no_message_and_no_signal(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $events = new RecordingEventPublisher;
        $wakeup = new RecordingWakeupNotifier;
        $this->application()->instance(EventPublisher::class, $events);
        $this->application()->instance(WakeupNotifier::class, $wakeup);

        try {
            $db->transaction(function () use ($db): void {
                $db->table('orders')->insert(['id' => 1]);
                $this->recorder()->record(new SampleEvent);

                throw new \DomainException('payment declined');
            });
        } catch (\DomainException) {
        }

        self::assertSame(0, $db->table('orders')->count());
        self::assertSame(0, $db->table('outbox_messages')->count());
        self::assertSame([], $events->published);
        self::assertSame([], $wakeup->notified);
    }
}
