<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Message\MessageDraft;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\DbMessageRepository;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class MessageRepositoryTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_a_message_is_read_back_exactly_as_written(string $server): void
    {
        $db = $this->freshDatabase($server);
        // A session time zone other than UTC must not move stored times.
        $db->statement($db->getDriverName() === 'pgsql' ? "SET TIME ZONE '+05:30'" : "SET time_zone = '+05:30'");
        $draft = $this->draft(key: 'order.placed:1', metadata: '{"source":"import"}');

        $stored = $this->repository()->insert($this->tenant(), $draft, 0);
        $record = $this->repository()->find($this->tenant(), $draft->id);

        self::assertFalse($stored->duplicate);
        self::assertNotNull($record);
        self::assertSame($draft->payload, $record->payload);
        self::assertSame($draft->payloadHash(), $record->payloadHash);
        self::assertSame(strlen($draft->payload), $record->payloadBytes);
        self::assertSame('order.placed', $record->eventType);
        self::assertSame('order.placed:1', $record->idempotencyKey);
        self::assertSame(['source' => 'import'], json_decode((string) $record->metadata, true));
        self::assertSame('2026-03-01T10:00:00.123456+00:00', $record->occurredAt->format('Y-m-d\TH:i:s.uP'));
        self::assertEqualsWithDelta(time(), $record->recordedAt->getTimestamp(), 60);
    }

    #[DataProvider('engines')]
    public function test_a_message_without_destinations_is_complete_at_once(string $server): void
    {
        $this->freshDatabase($server);
        $none = $this->draft();
        $some = $this->draft();

        $this->repository()->insert($this->tenant(), $none, 0);
        $this->repository()->insert($this->tenant(), $some, 2);

        $complete = $this->repository()->find($this->tenant(), $none->id);
        $pending = $this->repository()->find($this->tenant(), $some->id);
        self::assertSame(MessageStatus::NoDestinations, $complete?->status);
        self::assertNotNull($complete->completedAt);
        self::assertSame(MessageStatus::Pending, $pending?->status);
        self::assertNull($pending->completedAt);
        self::assertSame(2, $pending->deliveryCount);
    }

    #[DataProvider('engines')]
    public function test_a_taken_key_returns_the_first_message_and_writes_nothing(string $server): void
    {
        $db = $this->freshDatabase($server);
        $first = $this->draft(key: 'k');
        $this->repository()->insert($this->tenant(), $first, 0);

        $db->transaction(function () use ($db, $first): void {
            $stored = $this->repository()->insert($this->tenant(), $this->draft(key: 'k', payload: '{"n":2}'), 0);

            self::assertTrue($stored->duplicate);
            self::assertSame($first->id->value, $stored->id->value);
            self::assertSame($first->payloadHash(), $stored->payloadHash);
            // The transaction is still usable.
            self::assertSame(1, $db->table('outbox_messages')->count());
        });
    }

    #[DataProvider('engines')]
    public function test_keys_are_scoped_by_tenant_and_producer(string $server): void
    {
        $db = $this->freshDatabase($server);
        $repository = $this->repository();

        $repository->insert($this->tenant(), $this->draft(key: 'k'), 0);
        $repository->insert($this->tenant('other'), $this->draft(key: 'k'), 0);
        $repository->insert($this->tenant(), $this->draft(key: 'k', producer: 'billing'), 0);
        $repository->insert($this->tenant(), $this->draft(key: 'K'), 0);
        $repository->insert($this->tenant(), $this->draft(key: 'k '), 0);

        self::assertSame(5, $db->table('outbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_a_message_is_not_visible_to_another_tenant(string $server): void
    {
        $this->freshDatabase($server);
        $draft = $this->draft();
        $this->repository()->insert($this->tenant(), $draft, 0);

        self::assertNull($this->repository()->find($this->tenant('other'), $draft->id));
    }

    /**
     * The caller's transaction has already read the table, so on MySQL its
     * snapshot predates the other commit.
     */
    #[DataProvider('engines')]
    public function test_a_key_committed_after_the_transaction_started_is_reported_as_taken(string $server): void
    {
        $db = $this->freshDatabase($server);
        $other = $this->defineConnection('other', TestServers::connection($server));
        $first = $this->draft(key: 'k');

        $db->transaction(function () use ($db, $other, $first): void {
            self::assertSame(0, $db->table('outbox_messages')->count());

            $this->repository()->insert($this->tenant('default', $other), $first, 0);

            $stored = $this->repository()->insert($this->tenant(), $this->draft(key: 'k'), 0);

            self::assertTrue($stored->duplicate);
            self::assertSame($first->id->value, $stored->id->value);
        });
    }

    private function repository(): DbMessageRepository
    {
        return $this->application()->make(DbMessageRepository::class);
    }

    private function tenant(string $id = 'default', ?Connection $connection = null): TenantContext
    {
        return new TenantContext($id, (string) ($connection?->getName() ?? 'lrm'));
    }

    private function draft(?string $key = null, string $payload = '{"n":1}', string $producer = 'shop', ?string $metadata = null): MessageDraft
    {
        return new MessageDraft(
            id: new MessageId(Uuid::uuid7()->toString()),
            producer: $producer,
            eventType: new EventType('order.placed'),
            schemaVersion: 1,
            aggregateType: 'order',
            aggregateId: '1',
            idempotencyKey: $key,
            payload: $payload,
            correlationId: 'correlation',
            causationId: null,
            metadata: $metadata,
            occurredAt: new \DateTimeImmutable('2026-03-01T15:30:00.123456+05:30'),
        );
    }
}
