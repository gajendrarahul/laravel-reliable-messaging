<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryStatus;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageDraft;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageRecord;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageSettlement;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Domain\Message\Settlement;
use Gajendrarahul\ReliableMessaging\Domain\Message\StoredMessageRef;
use Gajendrarahul\ReliableMessaging\Domain\Message\UnsettledMessage;
use Gajendrarahul\ReliableMessaging\Domain\Retention\PruneCounts;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialect;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;

final class DbMessageRepository implements MessageRepository
{
    use ReadsRows;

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

        return new MessageRecord(
            id: new MessageId($this->text($row, 'id')),
            tenantId: $this->text($row, 'tenant_id'),
            producer: $this->text($row, 'producer'),
            eventType: $this->text($row, 'event_type'),
            schemaVersion: $this->integer($row, 'schema_version'),
            aggregateType: $this->text($row, 'aggregate_type'),
            aggregateId: $this->text($row, 'aggregate_id'),
            idempotencyKey: $this->nullableText($row, 'idempotency_key'),
            payload: $this->text($row, 'payload'),
            payloadHash: $this->text($row, 'payload_hash'),
            payloadBytes: $this->integer($row, 'payload_bytes'),
            correlationId: $this->text($row, 'correlation_id'),
            causationId: $this->nullableText($row, 'causation_id'),
            metadata: $this->nullableText($row, 'metadata'),
            status: MessageStatus::from($this->text($row, 'status')),
            deliveryCount: $this->integer($row, 'delivery_count'),
            occurredAt: $this->time($row, 'occurred_at'),
            recordedAt: $this->time($row, 'recorded_at'),
            completedAt: $this->nullableTime($row, 'completed_at'),
        );
    }

    public function settle(TenantContext $tenant, MessageId $id): Settlement
    {
        $connection = $this->connection($tenant);
        $now = new Expression($this->dialects->for($connection)->dbNow());
        $message = $connection->table($this->tables->messages())
            ->useWritePdo()
            ->where('tenant_id', $tenant->tenantId)
            ->where('id', $id->value);

        // Locking first makes concurrent settles count each other's committed deliveries.
        $row = (array) ((clone $message)->lockForUpdate()->first(['status', 'correlation_id'])
            ?? throw new \LogicException('Cannot settle a message that does not exist.'));
        $current = MessageStatus::from($this->text($row, 'status'));
        $correlation = $this->text($row, 'correlation_id');

        if ($current === MessageStatus::NoDestinations) {
            return new Settlement($current, false, 0, $correlation);
        }

        $counts = $connection->table($this->tables->deliveries())
            ->useWritePdo()
            ->where('message_id', $id->value)
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) AS total')
            ->get()
            ->all();
        $statuses = [];
        $dead = 0;

        foreach ($counts as $count) {
            $count = (array) $count;
            $delivery = DeliveryStatus::from($this->text($count, 'status'));
            $statuses[] = $delivery;

            if ($delivery === DeliveryStatus::DeadLettered) {
                $dead = $this->integer($count, 'total');
            }
        }

        $status = MessageSettlement::statusFor($statuses);

        if ($status !== $current) {
            $message->update([
                'status' => $status->value,
                'completed_at' => $status === MessageStatus::Completed ? $now : null,
                'updated_at' => $now,
            ]);
        }

        return new Settlement($status, $status !== $current, $dead, $correlation);
    }

    public function findUnsettled(TenantContext $tenant, int $limit, int $minAgeSeconds, ?array $tenants = null, array $excludeTenants = []): array
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        $messages = $this->tables->messages();
        $deliveries = $this->tables->deliveries();

        $query = $connection->table($messages)
            ->useWritePdo()
            ->where('status', MessageStatus::Pending->value)
            ->whereRaw('recorded_at < '.$dialect->addSeconds($dialect->dbNow()), [-$minAgeSeconds])
            ->whereNotExists(static function (Builder $open) use ($messages, $deliveries): void {
                $open->from($deliveries)
                    ->whereColumn($deliveries.'.message_id', $messages.'.id')
                    ->whereIn($deliveries.'.status', [DeliveryStatus::Pending->value, DeliveryStatus::InFlight->value]);
            });

        if ($tenants !== null) {
            $query->whereIn('tenant_id', $tenants);
        }

        if ($excludeTenants !== []) {
            $query->whereNotIn('tenant_id', $excludeTenants);
        }

        $rows = $query->limit($limit)->lock('for update skip locked')->get(['id', 'tenant_id'])->all();

        return array_values(array_map(function (object $row): UnsettledMessage {
            $row = (array) $row;

            return new UnsettledMessage($this->text($row, 'tenant_id'), new MessageId($this->text($row, 'id')));
        }, $rows));
    }

    public function pruneCompleted(TenantContext $scope, \DateTimeImmutable $before, int $chunk, ?array $tenants = null): PruneCounts
    {
        $connection = $this->connection($scope);
        // A finished message never changes again, so nothing needs locking first.
        $ids = $this->completedBefore($connection, $before, $tenants)->limit($chunk)->pluck('id')->all();

        return $this->delete($connection, array_values(array_filter($ids, is_string(...))));
    }

    public function pruneDeadLettered(TenantContext $scope, \DateTimeImmutable $before, int $chunk, ?array $tenants = null): PruneCounts
    {
        $connection = $this->connection($scope);
        $candidates = $this->deadBefore($connection, $before, $tenants)->limit($chunk)->pluck('id')->all();

        if ($candidates === []) {
            return new PruneCounts;
        }

        // A replay may be under way. Deliveries are locked before messages, as
        // everywhere, and then both are looked at again.
        $open = $connection->table($this->tables->deliveries())
            ->useWritePdo()
            ->whereIn('message_id', $candidates)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['message_id', 'status'])
            ->filter(fn (object $row): bool => in_array(
                $this->text((array) $row, 'status'),
                [DeliveryStatus::Pending->value, DeliveryStatus::InFlight->value],
                true,
            ))
            ->map(fn (object $row): string => $this->text((array) $row, 'message_id'))
            ->all();
        $ids = $this->deadBefore($connection, $before, $tenants)
            ->whereIn('id', $candidates)
            ->whereNotIn('id', array_values($open))
            ->lockForUpdate()
            ->pluck('id')
            ->all();

        return $this->delete($connection, array_values(array_filter($ids, is_string(...))));
    }

    public function countPrunable(TenantContext $scope, \DateTimeImmutable $completedBefore, ?\DateTimeImmutable $deadBefore = null, ?array $tenants = null): int
    {
        $connection = $this->connection($scope);
        $count = $this->completedBefore($connection, $completedBefore, $tenants)->count();

        return $deadBefore === null ? $count : $count + $this->deadBefore($connection, $deadBefore, $tenants)->count();
    }

    /**
     * @param  list<string>|null  $tenants
     */
    private function completedBefore(Connection $connection, \DateTimeImmutable $before, ?array $tenants): Builder
    {
        return $this->prunable($connection, $tenants)
            ->whereIn('status', [MessageStatus::Completed->value, MessageStatus::NoDestinations->value])
            ->where('completed_at', '<', $this->dialects->for($connection)->timestamp($before));
    }

    /**
     * @param  list<string>|null  $tenants
     */
    private function deadBefore(Connection $connection, \DateTimeImmutable $before, ?array $tenants): Builder
    {
        return $this->prunable($connection, $tenants)
            ->where('status', MessageStatus::DeadLettered->value)
            ->where('updated_at', '<', $this->dialects->for($connection)->timestamp($before));
    }

    /**
     * @param  list<string>|null  $tenants
     */
    private function prunable(Connection $connection, ?array $tenants): Builder
    {
        $query = $connection->table($this->tables->messages())->useWritePdo();

        return $tenants === null ? $query : $query->whereIn('tenant_id', $tenants);
    }

    /**
     * Children first: the foreign keys refuse any other order.
     *
     * @param  list<string>  $messages
     */
    private function delete(Connection $connection, array $messages): PruneCounts
    {
        if ($messages === []) {
            return new PruneCounts;
        }

        $deliveries = $connection->table($this->tables->deliveries())
            ->useWritePdo()
            ->whereIn('message_id', $messages)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->all();
        $attempts = 0;

        // Many messages can have many deliveries, so in pieces.
        foreach (array_chunk($deliveries, 1000) as $some) {
            $attempts += $connection->table($this->tables->attempts())->whereIn('delivery_id', $some)->delete();
        }

        foreach (array_chunk($deliveries, 1000) as $some) {
            $connection->table($this->tables->deliveries())->whereIn('id', $some)->delete();
        }

        return new PruneCounts(
            $connection->table($this->tables->messages())->whereIn('id', $messages)->delete(),
            count($deliveries),
            $attempts,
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
            $this->integer($row, 'delivery_count'),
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
}
