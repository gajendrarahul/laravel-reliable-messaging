<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CancelledDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CompletionCommand;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryStatus;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\PlannedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Expression;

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
            ." last_attempt_at = {$now}, lease_expires_at = {$dialect->addSeconds($now)}, updated_at = {$now}"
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

    public function release(TenantContext $tenant, DeliveryId $id, LeaseToken $lease, ?int $deferSeconds = null, ?DeferReason $reason = null): bool
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        $now = $dialect->dbNow();
        $table = $connection->getTablePrefix().$this->tables->deliveries();

        [$defer, $deferBindings] = $deferSeconds === null
            ? ['', []]
            : [', available_at = '.$dialect->addSeconds($now).', deferral_count = deferral_count + 1', [$deferSeconds]];

        return $connection->update(
            "UPDATE {$table} SET status = 'pending', lease_token = NULL, lease_expires_at = NULL, leased_by = NULL,"
                ." claimed_at = NULL, updated_at = {$now}{$defer}"
                ." WHERE id = ? AND tenant_id = ? AND lease_token = ? AND status = 'in_flight' AND attempt_started_at IS NULL",
            [...$deferBindings, $id->value, $tenant->tenantId, $lease->value],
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

    private function connection(TenantContext $tenant): Connection
    {
        $connection = $this->connections->connection($tenant->connectionName);

        if (! $connection instanceof Connection) {
            throw new \LogicException('LRM needs an Illuminate\\Database\\Connection.');
        }

        return $connection;
    }
}
