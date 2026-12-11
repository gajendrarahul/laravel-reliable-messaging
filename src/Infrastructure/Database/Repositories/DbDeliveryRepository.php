<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CancelledDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryStatus;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\PlannedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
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
