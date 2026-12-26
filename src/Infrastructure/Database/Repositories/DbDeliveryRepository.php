<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadDelivery;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterCursor;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterView;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CancelledDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CompletionCommand;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryStatus;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\PlannedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;

final class DbDeliveryRepository implements DeliveryRepository
{
    use ReadsRows;

    /** Keeps statements well under both engines' parameter limits. */
    private const CHUNK = 1000;

    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly TableNames $tables,
        private readonly SqlDialectFactory $dialects,
    ) {}

    public function insertPlanned(TenantContext $tenant, MessageId $message, array $plan): void
    {
        $connection = $this->connection($tenant);
        $now = new Expression($this->dialects->for($connection)->dbNow());

        foreach (array_chunk($plan, self::CHUNK) as $chunk) {
            $connection->table($this->tables->deliveries())->insert(array_map(
                static fn (PlannedDelivery $delivery): array => [
                    'id' => $delivery->id->value,
                    'tenant_id' => $tenant->tenantId,
                    'message_id' => $message->value,
                    'endpoint_id' => $delivery->endpointId->value,
                    'max_attempts' => $delivery->maxAttempts,
                    'available_at' => $now,
                    'endpoint_config_version' => $delivery->endpointConfigVersion,
                ],
                $chunk,
            ));
        }
    }

    public function beginAttempt(TenantContext $tenant, DeliveryId $id, LeaseToken $lease, int $leaseSeconds): ?int
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        // Statement time, not transaction time: this is when the request starts.
        $now = $dialect->clockNow();
        $table = $connection->getTablePrefix().$this->tables->deliveries();

        $update = "UPDATE {$table} SET attempt_count = attempt_count + 1, attempt_started_at = {$now},"
            ." last_attempt_at = {$now}, lease_expires_at = {$dialect->addSeconds($now)}, deferred_since = NULL, updated_at = {$now}"
            ." WHERE id = ? AND tenant_id = ? AND lease_token = ? AND status = 'in_flight'";
        $bindings = [$leaseSeconds, $id->value, $tenant->tenantId, $lease->value];
        $returning = $dialect->returningClause('attempt_count');

        if ($returning !== null) {
            $rows = $connection->select($update.' '.$returning, $bindings, false);
            $connection->recordsHaveBeenModified($rows !== []);

            return $rows === [] ? null : $this->integer((array) $rows[0], 'attempt_count');
        }

        if ($connection->update($update, $bindings) !== 1) {
            return null;
        }

        $row = $connection->table($this->tables->deliveries())
            ->useWritePdo()
            ->where('id', $id->value)
            ->where('lease_token', $lease->value)
            ->first(['attempt_count']);

        return $row === null ? null : $this->integer((array) $row, 'attempt_count');
    }

    public function complete(TenantContext $tenant, CompletionCommand $command): bool
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        $now = $dialect->dbNow();
        $table = $connection->getTablePrefix().$this->tables->deliveries();

        [$outcome, $outcomeBindings] = match ($command->status) {
            DeliveryStatus::Delivered => ["delivered_at = {$now}", []],
            DeliveryStatus::DeadLettered => ["dead_lettered_at = {$now}", []],
            DeliveryStatus::Pending => ['available_at = '.$dialect->addSeconds($now), [$command->retryDelaySeconds ?? 0]],
            default => throw new \LogicException('An attempt cannot end as '.$command->status->value.'.'),
        };

        return $connection->update(
            "UPDATE {$table} SET status = ?, {$outcome}, lease_token = NULL, lease_expires_at = NULL, leased_by = NULL,"
                ." last_failure_class = ?, last_failure_code = ?, last_http_status = ?, updated_at = {$now}"
                ." WHERE id = ? AND tenant_id = ? AND lease_token = ? AND status = 'in_flight' AND attempt_started_at IS NOT NULL",
            [
                $command->status->value,
                ...$outcomeBindings,
                $command->failureClass?->value,
                $command->failureCode,
                $command->httpStatus,
                $command->deliveryId->value,
                $tenant->tenantId,
                $command->lease->value,
            ],
        ) === 1;
    }

    public function release(TenantContext $tenant, DeliveryId $id, LeaseToken $lease, ?int $deferSeconds = null, ?DeferReason $reason = null, ?int $maxDeferralSeconds = null): bool
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        $now = $dialect->dbNow();
        $table = $connection->getTablePrefix().$this->tables->deliveries();

        [$defer, $deferBindings] = $deferSeconds === null
            ? ['', []]
            : [', available_at = '.$dialect->addSeconds($now).', deferral_count = deferral_count + 1', [$deferSeconds]];
        [$limit, $limitBindings] = $maxDeferralSeconds === null
            ? ['', []]
            : [" AND (deferred_since IS NULL OR {$dialect->addSeconds('deferred_since')} > {$now})", [$maxDeferralSeconds]];

        // A tenant that cannot be reached says nothing about the endpoint, so that wait does not count towards the limit.
        if ($deferSeconds !== null && $reason !== DeferReason::TenantUnavailable) {
            $defer .= ", deferred_since = COALESCE(deferred_since, {$now})";
        }

        return $connection->update(
            "UPDATE {$table} SET status = 'pending', lease_token = NULL, lease_expires_at = NULL, leased_by = NULL,"
                ." claimed_at = NULL, updated_at = {$now}{$defer}"
                ." WHERE id = ? AND tenant_id = ? AND lease_token = ? AND status = 'in_flight' AND attempt_started_at IS NULL{$limit}",
            [...$deferBindings, $id->value, $tenant->tenantId, $lease->value, ...$limitBindings],
        ) === 1;
    }

    public function expireDeferred(TenantContext $tenant, DeliveryId $id, LeaseToken $lease, int $maxDeferralSeconds, FailureClass $class, string $failureCode): bool
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        $now = $dialect->dbNow();
        $table = $connection->getTablePrefix().$this->tables->deliveries();

        return $connection->update(
            "UPDATE {$table} SET status = 'dead_lettered', dead_lettered_at = {$now}, lease_token = NULL, lease_expires_at = NULL,"
                ." leased_by = NULL, last_failure_class = ?, last_failure_code = ?, last_http_status = NULL, updated_at = {$now}"
                ." WHERE id = ? AND tenant_id = ? AND lease_token = ? AND status = 'in_flight' AND attempt_started_at IS NULL"
                ." AND {$dialect->addSeconds('deferred_since')} <= {$now}",
            [$class->value, $failureCode, $id->value, $tenant->tenantId, $lease->value, $maxDeferralSeconds],
        ) === 1;
    }

    public function cancelLeased(TenantContext $tenant, DeliveryId $id, LeaseToken $lease, string $failureCode): bool
    {
        $connection = $this->connection($tenant);
        $now = $this->dialects->for($connection)->dbNow();
        $table = $connection->getTablePrefix().$this->tables->deliveries();

        return $connection->update(
            "UPDATE {$table} SET status = 'cancelled', cancelled_at = {$now}, lease_token = NULL, lease_expires_at = NULL,"
                ." leased_by = NULL, last_failure_code = ?, updated_at = {$now}"
                ." WHERE id = ? AND tenant_id = ? AND lease_token = ? AND status = 'in_flight' AND attempt_started_at IS NULL",
            [$failureCode, $id->value, $tenant->tenantId, $lease->value],
        ) === 1;
    }

    public function cancelPendingForEndpoint(TenantContext $tenant, EndpointId $endpoint): array
    {
        $connection = $this->connection($tenant);
        $now = new Expression($this->dialects->for($connection)->dbNow());

        $rows = $connection->table($this->tables->deliveries())
            ->useWritePdo()
            ->where('endpoint_id', $endpoint->value)
            ->where('status', DeliveryStatus::Pending->value)
            ->where('tenant_id', $tenant->tenantId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'message_id'])
            ->all();

        $cancelled = array_values(array_map(function (object $row): CancelledDelivery {
            $row = (array) $row;

            return new CancelledDelivery(new DeliveryId($this->text($row, 'id')), new MessageId($this->text($row, 'message_id')));
        }, $rows));

        foreach (array_chunk($cancelled, self::CHUNK) as $chunk) {
            $connection->table($this->tables->deliveries())
                ->whereIn('id', array_map(static fn (CancelledDelivery $delivery): string => $delivery->id->value, $chunk))
                ->where('status', DeliveryStatus::Pending->value)
                ->update([
                    'status' => DeliveryStatus::Cancelled->value,
                    'cancelled_at' => $now,
                    'updated_at' => $now,
                ]);
        }

        return $cancelled;
    }

    public function findDeadLetters(TenantContext $tenant, DeadLetterFilter $filter, int $limit, ?DeadLetterCursor $after = null): array
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        $attempts = $this->tables->attempts();

        $query = $connection->table($this->tables->deliveries().' as d')
            ->useWritePdo()
            ->join($this->tables->messages().' as m', 'm.id', '=', 'd.message_id')
            ->join($this->tables->endpoints().' as e', 'e.id', '=', 'd.endpoint_id')
            // The attempt that dead-lettered it, for what the receiver said.
            ->leftJoin($attempts.' as a', static function (JoinClause $join): void {
                $join->on('a.delivery_id', '=', 'd.id')->on('a.attempt_number', '=', 'd.attempt_count');
            })
            ->where('d.tenant_id', $tenant->tenantId)
            ->where('d.status', DeliveryStatus::DeadLettered->value);

        $conditions = [
            'd.endpoint_id' => $filter->endpointId?->value,
            'd.last_failure_class' => $filter->failureClass?->value,
            'd.last_failure_code' => $filter->failureCode,
            'd.message_id' => $filter->messageId?->value,
            'm.event_type' => $filter->eventType,
            'm.aggregate_type' => $filter->aggregateType,
            'm.aggregate_id' => $filter->aggregateId,
        ];

        foreach (array_filter($conditions, static fn (?string $value): bool => $value !== null) as $column => $value) {
            $query->where($column, $value);
        }

        if ($filter->since !== null) {
            $query->where('d.dead_lettered_at', '>=', $dialect->timestamp($filter->since));
        }

        if ($filter->until !== null) {
            $query->where('d.dead_lettered_at', '<', $dialect->timestamp($filter->until));
        }

        if ($after !== null) {
            $time = $dialect->timestamp($after->deadLetteredAt);
            $query->where(static function (Builder $later) use ($time, $after): void {
                $later->where('d.dead_lettered_at', '>', $time)
                    ->orWhere(static function (Builder $same) use ($time, $after): void {
                        $same->where('d.dead_lettered_at', $time)->where('d.id', '>', $after->id->value);
                    });
            });
        }

        $rows = $query->orderBy('d.dead_lettered_at')->orderBy('d.id')->limit($limit)->get([
            'd.id', 'd.message_id', 'd.endpoint_id', 'd.attempt_count', 'd.replay_count', 'd.last_failure_class',
            'd.last_failure_code', 'd.last_http_status', 'd.dead_lettered_at', 'm.event_type', 'e.name as endpoint_name',
            'a.error_message', 'a.response_excerpt',
        ])->all();

        return array_values(array_map(function (object $row): DeadLetterView {
            $row = (array) $row;
            $class = $this->nullableText($row, 'last_failure_class');

            return new DeadLetterView(
                new DeliveryId($this->text($row, 'id')),
                new MessageId($this->text($row, 'message_id')),
                $this->text($row, 'event_type'),
                new EndpointId($this->text($row, 'endpoint_id')),
                $this->text($row, 'endpoint_name'),
                $this->integer($row, 'attempt_count'),
                $this->integer($row, 'replay_count'),
                $class === null ? null : FailureClass::from($class),
                $this->nullableText($row, 'last_failure_code'),
                $this->nullableInteger($row, 'last_http_status'),
                $this->nullableText($row, 'error_message'),
                $this->nullableText($row, 'response_excerpt'),
                $this->time($row, 'dead_lettered_at'),
            );
        }, $rows));
    }

    public function lockDeadLetters(TenantContext $tenant, array $ids): array
    {
        $connection = $this->connection($tenant);
        $rows = $this->dialects->for($connection)->lockInPrimaryKeyOrder(
            $connection->table($this->tables->deliveries())
                ->useWritePdo()
                ->whereIn('id', array_map(static fn (DeliveryId $id): string => $id->value, $ids))
                ->where('tenant_id', $tenant->tenantId)
                ->where('status', DeliveryStatus::DeadLettered->value)
                ->orderBy('id'),
        )->lockForUpdate()
            ->get(['id', 'message_id', 'endpoint_id', 'last_failure_code'])
            ->all();

        return array_values(array_map(function (object $row): DeadDelivery {
            $row = (array) $row;

            return new DeadDelivery(
                new DeliveryId($this->text($row, 'id')),
                new MessageId($this->text($row, 'message_id')),
                new EndpointId($this->text($row, 'endpoint_id')),
                $this->nullableText($row, 'last_failure_code'),
            );
        }, $rows));
    }

    public function replay(TenantContext $tenant, DeliveryId $id, int $attemptBudget, int $delaySeconds): bool
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        $now = $dialect->dbNow();
        $table = $connection->getTablePrefix().$this->tables->deliveries();

        return $connection->update(
            "UPDATE {$table} SET status = 'pending', available_at = {$dialect->addSeconds($now)},"
                .' max_attempts = attempt_count + ?, replay_count = replay_count + 1, dead_lettered_at = NULL,'
                ." claimed_at = NULL, attempt_started_at = NULL, deferred_since = NULL, updated_at = {$now}"
                ." WHERE id = ? AND tenant_id = ? AND status = 'dead_lettered'",
            [$delaySeconds, $attemptBudget, $id->value, $tenant->tenantId],
        ) === 1;
    }

    public function discard(TenantContext $tenant, DeliveryId $id): bool
    {
        $connection = $this->connection($tenant);
        $now = new Expression($this->dialects->for($connection)->dbNow());

        return $connection->table($this->tables->deliveries())
            ->where('id', $id->value)
            ->where('tenant_id', $tenant->tenantId)
            ->where('status', DeliveryStatus::DeadLettered->value)
            ->update([
                'status' => DeliveryStatus::Cancelled->value,
                'cancelled_at' => $now,
                'updated_at' => $now,
            ]) === 1;
    }

    public function tenantsWithDeadLetters(TenantContext $scope): array
    {
        $tenants = $this->connection($scope)->table($this->tables->deliveries())
            ->useWritePdo()
            ->where('status', DeliveryStatus::DeadLettered->value)
            ->distinct()
            ->orderBy('tenant_id')
            ->pluck('tenant_id')
            ->all();

        return array_values(array_filter($tenants, is_string(...)));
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
