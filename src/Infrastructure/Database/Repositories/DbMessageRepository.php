<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageDraft;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageRecord;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Domain\Message\StoredMessageRef;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialect;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

final class DbMessageRepository implements MessageRepository
{
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly TableNames $tables,
        private readonly SqlDialectFactory $dialects,
    ) {}

    public function insert(TenantContext $tenant, MessageDraft $draft, int $deliveryCount): StoredMessageRef
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        $status = $deliveryCount === 0 ? MessageStatus::NoDestinations : MessageStatus::Pending;
        $hash = $draft->payloadHash();

        $row = [
            'id' => $draft->id->value,
            'tenant_id' => $tenant->tenantId,
            'producer' => $draft->producer,
            'event_type' => $draft->eventType->value,
            'schema_version' => $draft->schemaVersion,
            'aggregate_type' => $draft->aggregateType,
            'aggregate_id' => $draft->aggregateId,
            'idempotency_key' => $draft->idempotencyKey,
            'payload' => $draft->payload,
            'payload_hash' => $hash,
            'payload_bytes' => strlen($draft->payload),
            'correlation_id' => $draft->correlationId,
            'causation_id' => $draft->causationId,
            'metadata' => $draft->metadata,
            'status' => $status->value,
            'delivery_count' => $deliveryCount,
            'occurred_at' => $dialect->timestamp($draft->occurredAt),
        ];

        $inserted = $this->write($connection, $dialect, $row, $status);
        $created = new StoredMessageRef($draft->id, $hash, $status, $deliveryCount, false);

        // Without a key nothing can conflict.
        if ($draft->idempotencyKey === null || $inserted === true) {
            return $created;
        }

        $stored = $this->findByKey($connection, $dialect, $tenant, $draft->producer, $draft->idempotencyKey);

        return $stored->id->value === $draft->id->value ? $created : $stored;
    }

    public function find(TenantContext $tenant, MessageId $id): ?MessageRecord
    {
        $row = $this->connection($tenant)->table($this->tables->messages())
            ->useWritePdo()
            ->where('tenant_id', $tenant->tenantId)
            ->where('id', $id->value)
            ->first();

        if ($row === null) {
            return null;
        }

        $row = (array) $row;
        $completedAt = $this->nullableText($row, 'completed_at');

        return new MessageRecord(
            id: new MessageId($this->text($row, 'id')),
            tenantId: $this->text($row, 'tenant_id'),
            producer: $this->text($row, 'producer'),
            eventType: $this->text($row, 'event_type'),
            schemaVersion: (int) $this->text($row, 'schema_version'),
            aggregateType: $this->text($row, 'aggregate_type'),
            aggregateId: $this->text($row, 'aggregate_id'),
            idempotencyKey: $this->nullableText($row, 'idempotency_key'),
            payload: $this->text($row, 'payload'),
            payloadHash: $this->text($row, 'payload_hash'),
            payloadBytes: (int) $this->text($row, 'payload_bytes'),
            correlationId: $this->text($row, 'correlation_id'),
            causationId: $this->nullableText($row, 'causation_id'),
            metadata: $this->nullableText($row, 'metadata'),
            status: MessageStatus::from($this->text($row, 'status')),
            deliveryCount: (int) $this->text($row, 'delivery_count'),
            occurredAt: $this->time($this->text($row, 'occurred_at')),
            recordedAt: $this->time($this->text($row, 'recorded_at')),
            completedAt: $completedAt === null ? null : $this->time($completedAt),
        );
    }

    /**
     * @param  non-empty-array<string, int|string|null>  $row
     * @return bool|null whether the row was inserted, or null when the engine does not say
     */
    private function write(Connection $connection, SqlDialect $dialect, array $row, MessageStatus $status): ?bool
    {
        $sql = $dialect->upsertIgnore(
            $connection->getTablePrefix().$this->tables->messages(),
            array_keys($row),
            ['tenant_id', 'producer', 'idempotency_key'],
            'idempotency_key IS NOT NULL',
            // A message with nowhere to go is complete as soon as it exists.
            $status === MessageStatus::NoDestinations ? ['completed_at' => $dialect->dbNow()] : [],
        );
        $returning = $dialect->returningClause('id');

        if ($returning === null) {
            // MySQL's affected-row count depends on a connection flag, so it is not used.
            $connection->insert($sql, array_values($row));

            return null;
        }

        $returned = $connection->selectFromWriteConnection($sql.' '.$returning, array_values($row));
        $connection->recordsHaveBeenModified();

        return $returned !== [];
    }

    private function findByKey(Connection $connection, SqlDialect $dialect, TenantContext $tenant, string $producer, string $key): StoredMessageRef
    {
        $query = $connection->table($this->tables->messages())
            ->useWritePdo()
            ->where('tenant_id', $tenant->tenantId)
            ->where('producer', $producer)
            ->where('idempotency_key', $key);

        if ($dialect->needsLockingReadForLatestRow()) {
            $query->sharedLock();
        }

        $row = (array) ($query->first(['id', 'payload_hash', 'status', 'delivery_count'])
            ?? throw new \RuntimeException('The message holding this idempotency key disappeared during recording.'));

        return new StoredMessageRef(
            new MessageId($this->text($row, 'id')),
            $this->text($row, 'payload_hash'),
            MessageStatus::from($this->text($row, 'status')),
            (int) $this->text($row, 'delivery_count'),
            true,
        );
    }

    private function connection(TenantContext $tenant): Connection
    {
        $connection = $this->connections->connection($tenant->connectionName);

        if (! $connection instanceof Connection) {
            throw new \LogicException('LRM needs an Illuminate\\Database\\Connection.');
        }

        return $connection;
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function text(array $row, string $column): string
    {
        return $this->nullableText($row, $column)
            ?? throw new \UnexpectedValueException("Column {$column} is unexpectedly NULL.");
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function nullableText(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    private function time(string $value): \DateTimeImmutable
    {
        // PostgreSQL returns an offset; MySQL returns bare UTC.
        $utc = new \DateTimeZone('UTC');

        return (new \DateTimeImmutable($value, $utc))->setTimezone($utc);
    }
}
