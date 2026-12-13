<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** T7: the first request is stored, later ones with the same key are counted and nothing else changes. */
final class InboxIngestRepositoryTest extends InboxTestCase
{
    #[DataProvider('engines')]
    public function test_a_new_request_is_stored_pending_and_due(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $message = $this->newMessage('evt_1', '{"id":"evt_1"}', 'invoice.paid', 'stripe', 7, ['content-type' => 'application/json', 'user-agent' => 'Stripe/1.0']);

        $result = $this->ingest($message);

        self::assertTrue($result->inserted);
        self::assertSame($message->id, $result->id);
        self::assertSame(0, $result->duplicateCount);
        self::assertTrue($result->payloadMatches);
        $row = $this->inboxRow($db, $message->id);
        self::assertSame('pending', $row['status']);
        self::assertSame('default', $row['tenant_id']);
        self::assertSame('stripe', $row['source']);
        self::assertSame('evt_1', $row['idempotency_key']);
        self::assertSame('invoice.paid', $row['event_type']);
        self::assertSame('{"id":"evt_1"}', $row['payload']);
        self::assertSame(hash('sha256', '{"id":"evt_1"}'), $row['payload_hash']);
        // JSON columns do not keep the order of keys.
        self::assertEquals(['content-type' => 'application/json', 'user-agent' => 'Stripe/1.0'], $this->decoded($row['headers']));
        self::assertEquals(7, $row['max_attempts']);
        self::assertEquals(0, $row['attempt_count']);
        self::assertEquals(0, $row['duplicate_count']);
        self::assertNull($row['lease_token']);
        self::assertLessThan(5, abs(time() - $this->seconds($row['available_at'])));
    }

    #[DataProvider('engines')]
    public function test_a_second_request_with_the_same_key_is_a_duplicate_that_changes_nothing_else(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $first = $this->newMessage('evt_1');
        $this->ingest($first);
        $before = $this->inboxRow($db, $first->id);

        $second = $this->ingest($this->newMessage('evt_1'));
        $third = $this->ingest($this->newMessage('evt_1'));

        self::assertFalse($second->inserted);
        self::assertSame($first->id, $second->id);
        self::assertSame(1, $second->duplicateCount);
        self::assertSame(2, $third->duplicateCount);
        self::assertSame(1, $db->table('inbox_messages')->count());
        $after = $this->inboxRow($db, $first->id);
        self::assertEquals(2, $after['duplicate_count']);
        self::assertNotNull($after['last_duplicate_at']);
        self::assertSame($before['payload'], $after['payload']);
        self::assertSame($before['status'], $after['status']);
        self::assertSame($before['received_at'], $after['received_at']);
    }

    #[DataProvider('engines')]
    public function test_a_duplicate_with_a_different_body_is_reported_and_the_stored_body_stays(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $first = $this->newMessage('evt_1', '{"amount":1}');
        $this->ingest($first);

        $result = $this->ingest($this->newMessage('evt_1', '{"amount":2}'));

        self::assertFalse($result->inserted);
        self::assertFalse($result->payloadMatches);
        self::assertSame('{"amount":1}', $this->inboxRow($db, $first->id)['payload']);
    }

    #[DataProvider('engines')]
    public function test_the_same_key_in_another_source_or_tenant_is_a_different_message(string $server): void
    {
        $db = $this->inboxDatabase($server);

        $a = $this->ingest($this->newMessage('evt_1', source: 'stripe'));
        $b = $this->ingest($this->newMessage('evt_1', source: 'github'));
        $c = $this->ingest($this->newMessage('evt_1', source: 'stripe'), 'other');

        self::assertTrue($a->inserted);
        self::assertTrue($b->inserted);
        self::assertTrue($c->inserted);
        self::assertSame(3, $db->table('inbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_a_duplicate_of_a_message_in_any_status_is_still_a_duplicate(string $server): void
    {
        $db = $this->inboxDatabase($server);

        foreach (['processing', 'processed', 'dead_lettered', 'skipped'] as $status) {
            $first = $this->newMessage('evt_'.$status);
            $this->ingest($first);
            $values = match ($status) {
                'processing' => ['lease_token' => '0192b7f0-0000-7000-8000-000000000001', 'lease_expires_at' => '2099-01-01 00:00:00'],
                default => [],
            };
            $db->table('inbox_messages')->where('id', $first->id)->update(['status' => $status] + $values);

            $again = $this->ingest($this->newMessage('evt_'.$status));

            self::assertFalse($again->inserted, $status);
            self::assertSame($first->id, $again->id);
            self::assertSame($status, $this->inboxRow($db, $first->id)['status']);
        }
    }

    #[DataProvider('engines')]
    public function test_a_message_with_no_headers_and_no_event_type_is_stored(string $server): void
    {
        $db = $this->inboxDatabase($server);
        $message = $this->newMessage('evt_1', '{}', null, 'stripe', 5, []);

        $this->ingest($message);

        $row = $this->inboxRow($db, $message->id);
        self::assertNull($row['event_type']);
        self::assertSame([], $this->decoded($row['headers']));
    }
}
