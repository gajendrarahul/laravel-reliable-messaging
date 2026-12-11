<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class CheckConstraintTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_invalid_values_are_rejected_by_the_database(string $server): void
    {
        $db = $this->freshDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $message = $this->insertMessage($db);
        $delivery = $this->insertDelivery($db, $message, $endpoint);
        $inbox = $this->insertInboxMessage($db);

        $this->assertRejected(fn () => $this->insertMessage($db, ['status' => 'done']), 'ck_outbox_messages_status');
        $this->assertRejected(fn () => $this->insertMessage($db, ['status' => 'PENDING']), 'ck_outbox_messages_status');
        $this->assertRejected(fn () => $this->insertMessage($db, ['schema_version' => 0]), 'ck_outbox_messages_schema_version');
        $this->assertRejected(fn () => $this->insertMessage($db, ['payload_bytes' => -1]), 'ck_outbox_messages_payload_bytes');
        $this->assertRejected(fn () => $this->insertEndpoint($db, ['timeout_seconds' => 61]), 'ck_webhook_endpoints_timeout');
        $this->assertRejected(fn () => $this->insertEndpoint($db, ['connect_timeout_seconds' => 31]), 'ck_webhook_endpoints_connect_timeout');
        $this->assertRejected(fn () => $this->insertEndpoint($db, ['max_attempts' => 0]), 'ck_webhook_endpoints_max_attempts');
        $this->assertRejected(fn () => $db->table('outbox_deliveries')->where('id', $delivery)->update(['status' => 'sent']), 'ck_outbox_deliveries_status');
        $this->assertRejected(fn () => $db->table('outbox_deliveries')->where('id', $delivery)->update(['last_failure_class' => 'odd']), 'ck_outbox_deliveries_failure_class');
        $this->assertRejected(fn () => $db->table('inbox_messages')->where('id', $inbox)->update(['status' => 'done']), 'ck_inbox_messages_status');

        $this->assertRejected(fn () => $db->table('outbox_attempts')->insert([
            'id' => Uuid::uuid7()->toString(), 'tenant_id' => 'default', 'delivery_id' => $delivery,
            'attempt_number' => 1, 'outcome' => 'maybe', 'worker_id' => 'w', 'endpoint_config_version' => 1,
        ]), 'ck_outbox_attempts_outcome');

        $this->assertRejected(fn () => $db->table('inbox_attempts')->insert([
            'id' => Uuid::uuid7()->toString(), 'tenant_id' => 'default', 'inbox_message_id' => $inbox,
            'attempt_number' => 1, 'outcome' => 'maybe', 'worker_id' => 'w',
        ]), 'ck_inbox_attempts_outcome');

        $breaker = ['endpoint_id' => $endpoint, 'tenant_id' => 'default'];
        $this->assertRejected(fn () => $db->table('outbox_circuit_breakers')->insert($breaker + ['state' => 'ajar', 'next_probe_at' => '2026-01-01 00:00:00']), 'ck_circuit_breakers_state');
        $this->assertRejected(fn () => $db->table('outbox_circuit_breakers')->insert($breaker + ['state' => 'open']), 'ck_circuit_breakers_probe');
    }

    #[DataProvider('engines')]
    public function test_uniqueness_and_restricting_foreign_keys(string $server): void
    {
        $db = $this->freshDatabase($server);
        $endpoint = $this->insertEndpoint($db, ['name' => 'orders']);
        $message = $this->insertMessage($db, ['idempotency_key' => 'k1']);
        $this->insertDelivery($db, $message, $endpoint);

        $this->assertRejected(fn () => $this->insertEndpoint($db, ['name' => 'orders']), 'uq_webhook_endpoints_name');
        $this->assertRejected(fn () => $this->insertMessage($db, ['idempotency_key' => 'k1']), 'uq_outbox_messages_idempotency');
        $this->assertRejected(fn () => $this->insertDelivery($db, $message, $endpoint), 'uq_outbox_deliveries_message_endpoint');
        $this->assertRejected(fn () => $db->table('outbox_messages')->where('id', $message)->delete(), 'fk_outbox_deliveries_message');

        // Rows without a key never collide, and each tenant has its own key space.
        $this->insertMessage($db);
        $this->insertMessage($db);
        $this->insertMessage($db, ['tenant_id' => 'other', 'idempotency_key' => 'k1']);
        self::assertSame(4, $db->table('outbox_messages')->count());
    }

    /** Keys differing only in case or trailing space are different keys on both engines. */
    #[DataProvider('engines')]
    public function test_idempotency_keys_are_compared_exactly(string $server): void
    {
        $db = $this->freshDatabase($server);

        foreach (['key', 'KEY', 'key ', 'kéy'] as $key) {
            $this->insertMessage($db, ['idempotency_key' => $key]);
            $this->insertInboxMessage($db, ['idempotency_key' => $key]);
        }

        self::assertSame(4, $db->table('outbox_messages')->count());
        self::assertSame(4, $db->table('inbox_messages')->count());
    }
}
