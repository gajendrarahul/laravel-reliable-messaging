<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\IdempotencyConflict;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;

final class IdempotentRecordingTest extends RecordingTestCase
{
    #[DataProvider('engines')]
    public function test_the_same_fact_recorded_twice_is_stored_once(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $event = new SampleEvent(idempotencyKey: 'order.placed:42');
        $first = $this->recordInTransaction($db, $event);

        $second = $db->transaction(function () use ($db, $event) {
            $second = $this->recorder()->record($event);
            // On PostgreSQL an SQL error would have aborted the transaction.
            $db->table('orders')->insert(['id' => 1]);

            return $second;
        });

        self::assertTrue($second->duplicate);
        self::assertSame($first->messageId, $second->messageId);
        self::assertSame($first->status, $second->status);
        self::assertSame(1, $db->table('outbox_messages')->count());
        self::assertSame(1, $db->table('orders')->count());
    }

    #[DataProvider('engines')]
    public function test_a_different_payload_under_the_same_key_is_a_conflict(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $first = $this->recordInTransaction($db, new SampleEvent(idempotencyKey: 'k'));

        try {
            $db->transaction(function () use ($db): void {
                $db->table('orders')->insert(['id' => 1]);
                $this->recorder()->record(new SampleEvent(payload: ['id' => 43], idempotencyKey: 'k'));
            });
            self::fail('Expected IdempotencyConflict.');
        } catch (IdempotencyConflict $e) {
            self::assertSame($first->messageId, $e->existingMessageId);
        }

        self::assertSame(0, $db->table('orders')->count());
    }

    #[DataProvider('engines')]
    public function test_without_a_key_every_call_stores_a_message(string $server): void
    {
        $db = $this->recordingDatabase($server);

        $this->recordInTransaction($db, new SampleEvent);
        $this->recordInTransaction($db, new SampleEvent);

        self::assertSame(2, $db->table('outbox_messages')->count());
    }

    /**
     * One INSERT per call. MySQL needs one lookup for any keyed message, because
     * its reply does not say reliably whether the row was inserted.
     */
    #[DataProvider('engines')]
    public function test_the_statement_count_stays_within_budget(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $lookup = $db->getDriverName() === 'mysql' ? 1 : 0;
        $statements = 0;
        $db->listen(function () use (&$statements): void {
            $statements++;
        });
        $count = function (SampleEvent $event) use ($db, &$statements): int {
            $statements = 0;
            $this->recordInTransaction($db, $event);

            return $statements;
        };

        self::assertSame(1, $count(new SampleEvent));
        self::assertSame(1 + $lookup, $count(new SampleEvent(idempotencyKey: 'k')));
        self::assertSame(2, $count(new SampleEvent(idempotencyKey: 'k')));
    }
}
