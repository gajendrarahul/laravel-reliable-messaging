<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class DialectFragmentTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_database_time_is_utc_with_microseconds_whatever_the_session_zone(string $server): void
    {
        $db = $this->useServer($server);
        $dialect = (new SqlDialectFactory)->for($db);
        $db->statement($db->getDriverName() === 'pgsql' ? "SET TIME ZONE 'Asia/Tokyo'" : "SET time_zone = '+09:00'");

        $row = (array) $db->selectOne("SELECT {$dialect->dbNow()} AS db_now, {$dialect->addSeconds($dialect->dbNow())} AS later", [90]);

        self::assertIsString($row['db_now']);
        self::assertIsString($row['later']);
        self::assertMatchesRegularExpression('/\d\d:\d\d:\d\d\.\d+/', $row['db_now']);

        // MySQL returns no zone, so the value is read as UTC. PostgreSQL returns its offset.
        $utc = new \DateTimeZone('UTC');
        $now = new \DateTimeImmutable($row['db_now'], $utc);
        self::assertEqualsWithDelta(time(), $now->getTimestamp(), 60);
        self::assertSame(90, (new \DateTimeImmutable($row['later'], $utc))->getTimestamp() - $now->getTimestamp());
    }

    #[DataProvider('engines')]
    public function test_upsert_ignore_keeps_the_first_row_and_the_transaction_usable(string $server): void
    {
        $db = $this->freshDatabase($server);
        $columns = ['id', 'tenant_id', 'producer', 'event_type', 'aggregate_type', 'aggregate_id', 'idempotency_key', 'payload', 'payload_hash', 'payload_bytes', 'correlation_id', 'occurred_at'];
        $sql = (new SqlDialectFactory)->for($db)->upsertIgnore(
            'outbox_messages',
            $columns,
            ['tenant_id', 'producer', 'idempotency_key'],
            'idempotency_key IS NOT NULL',
        );
        $values = static fn (string $id): array => [$id, 'default', 'app', 'order.placed', 'order', '1', 'k1', '{}', str_repeat('a', 64), 2, 'c', '2026-01-01 00:00:00'];
        $first = Uuid::uuid7()->toString();

        $db->transaction(function () use ($db, $sql, $values, $first): void {
            $db->insert($sql, $values($first));
            $db->insert($sql, $values(Uuid::uuid7()->toString()));

            // On PostgreSQL an error here would have aborted the transaction.
            self::assertSame([$first], $db->table('outbox_messages')->pluck('id')->all());
        });
    }

    #[DataProvider('engines')]
    public function test_upsert_increment_counts_duplicates(string $server): void
    {
        $db = $this->freshDatabase($server);
        $sql = (new SqlDialectFactory)->for($db)->upsertIncrement(
            'inbox_messages',
            ['id', 'tenant_id', 'source', 'idempotency_key', 'payload', 'payload_hash', 'headers', 'verification_method', 'max_attempts', 'correlation_id'],
            ['tenant_id', 'source', 'idempotency_key'],
            'duplicate_count',
            ['last_duplicate_at', 'updated_at'],
        );

        for ($i = 0; $i < 3; $i++) {
            $db->insert($sql, [Uuid::uuid7()->toString(), 'default', 'stripe', 'evt_1', '{}', str_repeat('a', 64), '{}', 'standard_webhooks_v1', 12, 'c']);
        }

        $row = (array) $db->table('inbox_messages')->sole();
        self::assertEquals(2, $row['duplicate_count']);
        self::assertNotNull($row['last_duplicate_at']);
    }
}
