<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryCancelled;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageCompleted;
use Gajendrarahul\ReliableMessaging\Tests\Support\DeadLetterTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DiscardSettlesMessageTest extends DeadLetterTestCase
{
    #[DataProvider('engines')]
    public function test_discarding_the_last_dead_letter_completes_the_message(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $id = $this->deadLetter($db);
        $message = $this->text($this->delivery($db, $id)['message_id']);
        $this->insertDelivery($db, $message, $this->insertEndpoint($db), ['status' => 'delivered']);

        $result = $this->manager()->discardOutbound($this->tenant(), $this->ids([$id]), 'user:7', 'customer left');

        self::assertSame([[$id], 0], [$this->values($result->discarded), $result->skipped()]);
        self::assertSame('cancelled', $this->delivery($db, $id)['status']);
        self::assertNotNull($this->delivery($db, $id)['cancelled_at']);
        self::assertSame('completed', $this->messageStatusOf($db, $id));
        $cancelled = $this->published(DeliveryCancelled::class)[0];
        self::assertSame(['dead_letter_discarded', 'user:7'], [$cancelled->reason, $cancelled->actor]);
        self::assertSame($message, $this->published(MessageCompleted::class)[0]->messageId);
        $entry = $this->audited($db, 'delivery.discarded')[0];
        self::assertSame([$id, 'user:7', 'customer left'], [$entry['subject_id'], $entry['actor'], $entry['reason']]);
    }

    #[DataProvider('engines')]
    public function test_a_message_with_another_dead_letter_stays_dead_lettered(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $id = $this->deadLetter($db);
        $message = $this->text($this->delivery($db, $id)['message_id']);
        $this->insertDelivery($db, $message, $this->insertEndpoint($db), [
            'status' => 'dead_lettered',
            'dead_lettered_at' => '2026-02-01 00:00:00',
        ]);

        $this->manager()->discardOutbound($this->tenant(), $this->ids([$id]), 'user:7', 'one of two');

        self::assertSame('dead_lettered', $this->messageStatusOf($db, $id));
        self::assertSame([], $this->published(MessageCompleted::class));
    }

    #[DataProvider('engines')]
    public function test_a_discarded_delivery_cannot_come_back(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $id = $this->deadLetter($db);
        $this->manager()->discardOutbound($this->tenant(), new DeadLetterFilter, 'user:7', 'no longer needed');

        self::assertSame([], $this->manager()->replayOutbound($this->tenant(), $this->ids([$id]), 'user:7', 'oops')->replayed);
        self::assertSame('cancelled', $this->delivery($db, $id)['status']);
    }
}
