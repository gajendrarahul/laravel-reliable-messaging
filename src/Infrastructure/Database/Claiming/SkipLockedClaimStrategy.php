<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Claiming;

use Gajendrarahul\ReliableMessaging\Contracts\MessageClaimStrategy;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\DatabaseCapabilities;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\ReadsRows;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * What both engines share. The claim statements themselves differ and are
 * written out in each subclass, as in the strategy documents.
 */
abstract class SkipLockedClaimStrategy implements MessageClaimStrategy
{
    use ReadsRows;

    public function __construct(
        protected readonly ConnectionResolverInterface $connections,
        protected readonly TableNames $tables,
        protected readonly SqlDialectFactory $dialects,
        protected readonly TransactionRunner $transactions,
        protected readonly IdGenerator $ids,
    ) {}

    abstract public function supports(DatabaseCapabilities $capabilities): bool;

    public function lockExpired(TenantContext $tenant, ClaimTarget $target, int $limit, ?array $tenants = null, array $excludeTenants = []): array
    {
        $connection = $this->connection($tenant);

        if ($connection->transactionLevel() === 0) {
            throw new \LogicException('Expired leases can only be locked inside a transaction.');
        }

        $table = $this->table($connection, $target);
        $now = $this->dialects->for($connection)->dbNow();
        [$filter, $bindings] = $this->tenantFilter($tenants, $excludeTenants);

        $rows = $connection->select(
            "SELECT * FROM {$table} WHERE status = 'in_flight' AND lease_expires_at < {$now}{$filter}"
                .' ORDER BY lease_expires_at LIMIT ? FOR UPDATE SKIP LOCKED',
            [...$bindings, $limit],
            false,
        );

        return $this->hydrate($rows);
    }

    protected function table(Connection $connection, ClaimTarget $target): string
    {
        if ($target !== ClaimTarget::Deliveries) {
            throw new \LogicException('Inbox claiming is not built yet.');
        }

        return $connection->getTablePrefix().$this->tables->deliveries();
    }

    /**
     * @param  list<string>|null  $tenants
     * @param  list<string>  $excludeTenants
     * @return array{string, list<string>} an SQL fragment starting with " AND", and its bindings
     */
    protected function tenantFilter(?array $tenants, array $excludeTenants): array
    {
        $sql = '';
        $bindings = [];

        foreach (['IN' => $tenants ?? [], 'NOT IN' => $excludeTenants] as $operator => $ids) {
            if ($ids === []) {
                continue;
            }

            $sql .= " AND tenant_id {$operator} (".$this->placeholders(count($ids)).')';
            $bindings = [...$bindings, ...$ids];
        }

        return [$sql, $bindings];
    }

    protected function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<LeasedDelivery>
     */
    protected function hydrate(array $rows): array
    {
        return array_values(array_map(function (mixed $row): LeasedDelivery {
            $row = (array) $row;

            return new LeasedDelivery(
                id: new DeliveryId($this->text($row, 'id')),
                tenantId: $this->text($row, 'tenant_id'),
                messageId: new MessageId($this->text($row, 'message_id')),
                endpointId: new EndpointId($this->text($row, 'endpoint_id')),
                lease: new LeaseToken($this->text($row, 'lease_token')),
                leasedBy: $this->nullableText($row, 'leased_by') ?? '',
                attemptCount: $this->integer($row, 'attempt_count'),
                maxAttempts: $this->integer($row, 'max_attempts'),
                attemptStarted: $this->nullableText($row, 'attempt_started_at') !== null,
                endpointConfigVersion: $this->integer($row, 'endpoint_config_version'),
            );
        }, $rows));
    }

    protected function connection(TenantContext $tenant): Connection
    {
        $connection = $this->connections->connection($tenant->connectionName);

        if (! $connection instanceof Connection) {
            throw new \LogicException('LRM needs an Illuminate\\Database\\Connection.');
        }

        return $connection;
    }
}
