<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class LeaseCoherenceCheckTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_a_delivery_is_leased_exactly_while_in_flight(string $server): void
    {
        $db = $this->freshDatabase($server);
        $id = $this->insertDelivery($db, $this->insertMessage($db), $this->insertEndpoint($db));
        $row = fn () => $db->table('outbox_deliveries')->where('id', $id);
        $token = Uuid::uuid4()->toString();
        $expiry = '2026-01-01 00:01:00';

        $this->assertRejected(fn () => $row()->update(['status' => 'in_flight']), 'ck_outbox_deliveries_lease');
        $this->assertRejected(fn () => $row()->update(['status' => 'in_flight', 'lease_token' => $token]), 'ck_outbox_deliveries_lease');
        $this->assertRejected(fn () => $row()->update(['lease_token' => $token]), 'ck_outbox_deliveries_lease');

        self::assertSame(1, $row()->update(['status' => 'in_flight', 'lease_token' => $token, 'lease_expires_at' => $expiry]));
        $this->assertRejected(fn () => $row()->update(['status' => 'delivered']), 'ck_outbox_deliveries_lease');
        self::assertSame(1, $row()->update(['status' => 'delivered', 'lease_token' => null]));
    }

    #[DataProvider('engines')]
    public function test_an_inbox_message_is_leased_exactly_while_processing(string $server): void
    {
        $db = $this->freshDatabase($server);
        $id = $this->insertInboxMessage($db);
        $row = fn () => $db->table('inbox_messages')->where('id', $id);
        $token = Uuid::uuid4()->toString();

        $this->assertRejected(fn () => $row()->update(['status' => 'processing']), 'ck_inbox_messages_lease');
        $this->assertRejected(fn () => $row()->update(['lease_token' => $token]), 'ck_inbox_messages_lease');
        self::assertSame(1, $row()->update(['status' => 'processing', 'lease_token' => $token, 'lease_expires_at' => '2026-01-01 00:01:00']));
    }
}
