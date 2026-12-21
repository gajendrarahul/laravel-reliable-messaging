<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

use Gajendrarahul\ReliableMessaging\Contracts\InboxRepository;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxAttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxCompletion;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetter;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetterCursor;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxDeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxStatus;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\IngestResult;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\NewInboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/** docs/database/postgresql-strategy.md and mysql-strategy.md, "Inbox ingest"; docs/api/inbox-api.md for the rest. */
final class DbInboxRepository implements InboxRepository
{
    use ReadsRows;

    private const MAX_ERROR_MESSAGE = 1000;

    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly TableNames $tables,
        private readonly SqlDialectFactory $dialects,
        private readonly IdGenerator $ids,
    ) {}

    public function ingest(TenantContext $tenant, NewInboxMessage $message): IngestResult
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        $table = $connection->getTablePrefix().$this->tables->inboxMessages();

        $values = [
            'id' => $message->id,
            'tenant_id' => $tenant->tenantId,
            'source' => $message->source,
            'external_id' => $message->externalId,
            'idempotency_key' => $message->idempotencyKey,
            'event_type' => $message->eventType,
            'payload' => $message->payload,
            'payload_hash' => $message->payloadHash,
            'headers' => json_encode($message->headers === [] ? new \stdClass : $message->headers, JSON_THROW_ON_ERROR),
            'verification_method' => $message->verificationMethod,
            'signed_at' => $message->signedAt === null ? null : $dialect->timestamp($message->signedAt),
            'max_attempts' => $message->maxAttempts,
            'correlation_id' => $message->correlationId,
        ];
        $sql = $dialect->upsertIncrement(
            $table,
            array_keys($values),
            ['tenant_id', 'source', 'idempotency_key'],
            'duplicate_count',
            ['last_duplicate_at', 'updated_at'],
        );
        $bindings = array_values($values);

        if ($dialect->returningClause('id') !== null) {
            // xmax is zero on a row this statement inserted.
            $rows = $connection->select($sql.' RETURNING id, (xmax = 0) AS inserted, duplicate_count, payload_hash', $bindings, false);
            $connection->recordsHaveBeenModified(true);
            $row = (array) ($rows[0] ?? throw new \UnexpectedValueException('The inbox upsert returned no row.'));

            return new IngestResult(
                $this->text($row, 'id'),
                $this->boolean($row, 'inserted'),
                $this->integer($row, 'duplicate_count'),
                hash_equals($this->text($row, 'payload_hash'), $message->payloadHash),
            );
        }

        $connection->statement($sql, $bindings);

        // MySQL cannot say whether the statement inserted: a row stored under another id means a duplicate.
        $stored = $connection->table($this->tables->inboxMessages())
            ->useWritePdo()
            ->where('tenant_id', $tenant->tenantId)
            ->where('source', $message->source)
            ->where('idempotency_key', $message->idempotencyKey)
            ->first(['id', 'duplicate_count', 'payload_hash']);

        if ($stored === null) {
            throw new \UnexpectedValueException('The inbox row is not there right after it was stored.');
        }

        $row = (array) $stored;

        return new IngestResult(
            $this->text($row, 'id'),
            $this->text($row, 'id') === $message->id,
            $this->integer($row, 'duplicate_count'),
            hash_equals($this->text($row, 'payload_hash'), $message->payloadHash),
        );
    }

    public function beginAttempt(TenantContext $tenant, string $id, LeaseToken $lease, int $leaseSeconds): ?int
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        // Statement time, not transaction time: this is when the run starts.
        $now = $dialect->clockNow();
        $table = $connection->getTablePrefix().$this->tables->inboxMessages();

        $update = "UPDATE {$table} SET attempt_count = attempt_count + 1, attempt_started_at = {$now},"
            ." lease_expires_at = {$dialect->addSeconds($now)}, updated_at = {$now}"
            ." WHERE id = ? AND tenant_id = ? AND lease_token = ? AND status = 'processing'";
        $bindings = [$leaseSeconds, $id, $tenant->tenantId, $lease->value];
        $returning = $dialect->returningClause('attempt_count');

        if ($returning !== null) {
            $rows = $connection->select($update.' '.$returning, $bindings, false);
            $connection->recordsHaveBeenModified($rows !== []);

            return $rows === [] ? null : $this->integer((array) $rows[0], 'attempt_count');
        }

        if ($connection->update($update, $bindings) !== 1) {
            return null;
        }

        $row = $connection->table($this->tables->inboxMessages())
            ->useWritePdo()
            ->where('id', $id)
            ->where('lease_token', $lease->value)
            ->first(['attempt_count']);

        return $row === null ? null : $this->integer((array) $row, 'attempt_count');
    }

    public function lockForProcessing(TenantContext $tenant, string $id, LeaseToken $lease): ?InboxMessage
    {
        $connection = $this->connection($tenant);

        if ($connection->transactionLevel() === 0) {
            throw new \LogicException('An inbox message can only be locked for processing inside a transaction.');
        }

        $row = $connection->table($this->tables->inboxMessages())
            ->useWritePdo()
            ->where('id', $id)
            ->where('tenant_id', $tenant->tenantId)
            ->where('lease_token', $lease->value)
            ->where('status', InboxStatus::Processing->value)
            ->whereNotNull('attempt_started_at')
            ->lockForUpdate()
            ->first(['id', 'tenant_id', 'source', 'external_id', 'idempotency_key', 'event_type', 'payload', 'headers', 'received_at', 'correlation_id']);

        if ($row === null) {
            return null;
        }

        $row = (array) $row;
        $headers = json_decode($this->nullableText($row, 'headers') ?? '{}', true);

        return new InboxMessage(
            $this->text($row, 'id'),
            $this->text($row, 'tenant_id'),
            $this->text($row, 'source'),
            $this->nullableText($row, 'external_id'),
            $this->text($row, 'idempotency_key'),
            $this->nullableText($row, 'event_type'),
            $this->text($row, 'payload'),
            is_array($headers) ? array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $headers) : [],
            $this->time($row, 'received_at'),
            $this->text($row, 'correlation_id'),
        );
    }

    public function complete(TenantContext $tenant, InboxCompletion $command): bool
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        $now = $dialect->dbNow();
        $table = $connection->getTablePrefix().$this->tables->inboxMessages();

        [$outcome, $outcomeBindings] = match ($command->status) {
            InboxStatus::Processed, InboxStatus::Skipped => ["processed_at = {$now}", []],
            InboxStatus::DeadLettered => ["dead_lettered_at = {$now}", []],
            InboxStatus::Pending => ['available_at = '.$dialect->addSeconds($now), [$command->retryDelaySeconds ?? 0]],
            InboxStatus::Processing => throw new \LogicException('A run cannot end as processing.'),
        };

        return $connection->update(
            "UPDATE {$table} SET status = ?, {$outcome}, lease_token = NULL, lease_expires_at = NULL, leased_by = NULL,"
                ." last_failure_class = ?, last_failure_code = ?, updated_at = {$now}"
                ." WHERE id = ? AND tenant_id = ? AND lease_token = ? AND status = 'processing' AND attempt_started_at IS NOT NULL",
            [
                $command->status->value,
                ...$outcomeBindings,
                $command->failureClass?->value,
                $command->failureCode,
                $command->id,
                $tenant->tenantId,
                $command->lease->value,
            ],
        ) === 1;
    }

    public function release(TenantContext $tenant, string $id, LeaseToken $lease): bool
    {
        $connection = $this->connection($tenant);
        $now = $this->dialects->for($connection)->dbNow();
        $table = $connection->getTablePrefix().$this->tables->inboxMessages();

        return $connection->update(
            "UPDATE {$table} SET status = 'pending', lease_token = NULL, lease_expires_at = NULL, leased_by = NULL,"
                ." claimed_at = NULL, updated_at = {$now}"
                ." WHERE id = ? AND tenant_id = ? AND lease_token = ? AND status = 'processing' AND attempt_started_at IS NULL",
            [$id, $tenant->tenantId, $lease->value],
        ) === 1;
    }

    public function recordAttempt(TenantContext $tenant, InboxAttemptRecord $attempt): void
    {
        $connection = $this->connection($tenant);
        $attempts = $connection->getTablePrefix().$this->tables->inboxAttempts();
        $messages = $connection->getTablePrefix().$this->tables->inboxMessages();

        $values = [
            'id' => $this->ids->uuid7(),
            'tenant_id' => $tenant->tenantId,
            'inbox_message_id' => $attempt->inboxMessageId,
            'attempt_number' => $attempt->attemptNumber,
            'outcome' => $attempt->outcome->value,
            'processor' => $attempt->processor,
            'failure_class' => $attempt->failureClass?->value,
            'failure_code' => $attempt->failureCode,
            'error_message' => $attempt->errorMessage === null ? null : mb_substr($attempt->errorMessage, 0, self::MAX_ERROR_MESSAGE, 'UTF-8'),
            'duration_ms' => $attempt->durationMs,
            'worker_id' => $attempt->workerId,
        ];

        // started_at and next_available_at come from the message as it now stands.
        $connection->insert(
            "INSERT INTO {$attempts} (".implode(', ', array_keys($values)).', started_at, next_available_at)'
                .' VALUES ('.implode(', ', array_fill(0, count($values), '?'))
                .", (SELECT attempt_started_at FROM {$messages} WHERE id = ?)"
                .", (SELECT available_at FROM {$messages} WHERE id = ? AND status = 'pending'))",
            [...array_values($values), $attempt->inboxMessageId, $attempt->inboxMessageId],
        );
    }

    public function findDeadLetters(TenantContext $tenant, InboxDeadLetterFilter $filter, int $limit, ?InboxDeadLetterCursor $after = null): array
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);

        $query = $connection->table($this->tables->inboxMessages().' as m')
            ->useWritePdo()
            // The run that dead-lettered it, for what went wrong.
            ->leftJoin($this->tables->inboxAttempts().' as a', static function (JoinClause $join): void {
                $join->on('a.inbox_message_id', '=', 'm.id')->on('a.attempt_number', '=', 'm.attempt_count');
            })
            ->where('m.tenant_id', $tenant->tenantId)
            ->where('m.status', InboxStatus::DeadLettered->value);

        $conditions = [
            'm.source' => $filter->source,
            'm.event_type' => $filter->eventType,
            'm.last_failure_code' => $filter->failureCode,
        ];

        foreach (array_filter($conditions, static fn (?string $value): bool => $value !== null) as $column => $value) {
            $query->where($column, $value);
        }

        if ($filter->since !== null) {
            $query->where('m.dead_lettered_at', '>=', $dialect->timestamp($filter->since));
        }

        if ($filter->until !== null) {
            $query->where('m.dead_lettered_at', '<', $dialect->timestamp($filter->until));
        }

        if ($after !== null) {
            $time = $dialect->timestamp($after->deadLetteredAt);
            $query->where(static function (Builder $later) use ($time, $after): void {
                $later->where('m.dead_lettered_at', '>', $time)
                    ->orWhere(static function (Builder $same) use ($time, $after): void {
                        $same->where('m.dead_lettered_at', $time)->where('m.id', '>', $after->id);
                    });
            });
        }

        $rows = $query->orderBy('m.dead_lettered_at')->orderBy('m.id')->limit($limit)->get([
            'm.id', 'm.source', 'm.event_type', 'm.attempt_count', 'm.replay_count', 'm.last_failure_class',
            'm.last_failure_code', 'm.dead_lettered_at', 'a.error_message',
        ])->all();

        return array_values(array_map(function (object $row): InboxDeadLetter {
            $row = (array) $row;
            $class = $this->nullableText($row, 'last_failure_class');

            return new InboxDeadLetter(
                $this->text($row, 'id'),
                $this->text($row, 'source'),
                $this->nullableText($row, 'event_type'),
                $this->integer($row, 'attempt_count'),
                $this->integer($row, 'replay_count'),
                $class === null ? null : FailureClass::from($class),
                $this->nullableText($row, 'last_failure_code'),
                $this->nullableText($row, 'error_message'),
                $this->time($row, 'dead_lettered_at'),
            );
        }, $rows));
    }

    public function lockDeadLetters(TenantContext $tenant, array $ids): array
    {
        $connection = $this->connection($tenant);
        $found = $this->dialects->for($connection)->lockInPrimaryKeyOrder(
            $connection->table($this->tables->inboxMessages())
                ->useWritePdo()
                ->whereIn('id', $ids)
                ->where('tenant_id', $tenant->tenantId)
                ->where('status', InboxStatus::DeadLettered->value)
                ->orderBy('id'),
        )->lockForUpdate()
            ->pluck('id')
            ->all();

        return array_values(array_filter($found, is_string(...)));
    }

    public function replay(TenantContext $tenant, string $id, int $attemptBudget, int $delaySeconds): bool
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        $now = $dialect->dbNow();
        $table = $connection->getTablePrefix().$this->tables->inboxMessages();

        return $connection->update(
            "UPDATE {$table} SET status = 'pending', available_at = {$dialect->addSeconds($now)},"
                .' max_attempts = attempt_count + ?, replay_count = replay_count + 1, dead_lettered_at = NULL,'
                ." claimed_at = NULL, attempt_started_at = NULL, updated_at = {$now}"
                ." WHERE id = ? AND tenant_id = ? AND status = 'dead_lettered'",
            [$delaySeconds, $attemptBudget, $id, $tenant->tenantId],
        ) === 1;
    }

    public function discard(TenantContext $tenant, string $id): bool
    {
        $connection = $this->connection($tenant);
        $now = $this->dialects->for($connection)->dbNow();
        $table = $connection->getTablePrefix().$this->tables->inboxMessages();

        // Finished for good, so it is pruned like any other message that finished.
        return $connection->update(
            "UPDATE {$table} SET status = 'skipped', processed_at = {$now}, updated_at = {$now}"
                ." WHERE id = ? AND tenant_id = ? AND status = 'dead_lettered'",
            [$id, $tenant->tenantId],
        ) === 1;
    }

    public function tenantsWithDeadLetters(TenantContext $scope): array
    {
        $tenants = $this->connection($scope)->table($this->tables->inboxMessages())
            ->useWritePdo()
            ->where('status', InboxStatus::DeadLettered->value)
            ->distinct()
            ->orderBy('tenant_id')
            ->pluck('tenant_id')
            ->all();

        return array_values(array_filter($tenants, is_string(...)));
    }

    public function prune(TenantContext $scope, \DateTimeImmutable $before, int $limit, ?array $tenants = null): int
    {
        $connection = $this->connection($scope);
        $finished = [InboxStatus::Processed->value, InboxStatus::Skipped->value];

        $ids = $this->prunable($connection, $before, $tenants)
            ->orderBy('processed_at')
            ->limit($limit)
            ->pluck('id')
            ->all();
        $ids = array_values(array_filter($ids, is_string(...)));

        if ($ids === []) {
            return 0;
        }

        // The history goes first: its foreign key restricts.
        $connection->table($this->tables->inboxAttempts())->whereIn('inbox_message_id', $ids)->delete();

        return $connection->table($this->tables->inboxMessages())
            ->whereIn('id', $ids)
            ->whereIn('status', $finished)
            ->delete();
    }

    public function countPrunable(TenantContext $scope, \DateTimeImmutable $before, ?array $tenants = null): int
    {
        return $this->prunable($this->connection($scope), $before, $tenants)->count();
    }

    /**
     * @param  list<string>|null  $tenants
     */
    private function prunable(Connection $connection, \DateTimeImmutable $before, ?array $tenants): Builder
    {
        $query = $connection->table($this->tables->inboxMessages())
            ->useWritePdo()
            ->whereIn('status', [InboxStatus::Processed->value, InboxStatus::Skipped->value])
            ->where('processed_at', '<', $this->dialects->for($connection)->timestamp($before));

        return $tenants === null ? $query : $query->whereIn('tenant_id', $tenants);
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
