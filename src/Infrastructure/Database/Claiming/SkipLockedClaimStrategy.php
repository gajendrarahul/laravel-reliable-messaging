<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Claiming;

use Gajendrarahul\ReliableMessaging\Contracts\DeadlockDetector;
use Gajendrarahul\ReliableMessaging\Contracts\MessageClaimStrategy;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimBatch;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxClaimBatch;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\LeasedInboxMessage;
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

    private const MAX_TRIES = 5;

    public function __construct(
        protected readonly ConnectionResolverInterface $connections,
        protected readonly TableNames $tables,
        protected readonly SqlDialectFactory $dialects,
        protected readonly TransactionRunner $transactions,
        protected readonly IdGenerator $ids,
        private readonly DeadlockDetector $deadlocks,
    ) {}

    abstract public function supports(DatabaseCapabilities $capabilities): bool;

    /**
     * Leases due rows of the target's table in one transaction.
     *
     * @return array{LeaseToken, list<mixed>} the lease and the raw rows, oldest due first
     */
    abstract protected function claimRows(TenantContext $tenant, ClaimTarget $target, ClaimRequest $request): array;

    public function claim(TenantContext $tenant, ClaimTarget $target, ClaimRequest $request): ClaimBatch
    {
        $this->requireTarget($target, ClaimTarget::Deliveries);
        [$lease, $rows] = $this->claimAgainAfterDeadlock($tenant, $target, $request);

        return new ClaimBatch($lease, $this->hydrate($rows));
    }

    public function claimInbox(TenantContext $tenant, ClaimRequest $request): InboxClaimBatch
    {
        [$lease, $rows] = $this->claimAgainAfterDeadlock($tenant, ClaimTarget::Inbox, $request);

        return new InboxClaimBatch($lease, $this->hydrateInbox($rows));
    }

    /**
     * The server rolls back the whole claim it picks as a deadlock's victim, so
     * nothing is leased and claiming again is safe. Without this the worker would end.
     *
     * @return array{LeaseToken, list<mixed>}
     */
    private function claimAgainAfterDeadlock(TenantContext $tenant, ClaimTarget $target, ClaimRequest $request): array
    {
        for ($try = 1; ; $try++) {
            try {
                return $this->claimRows($tenant, $target, $request);
            } catch (\Throwable $e) {
                if ($try === self::MAX_TRIES || ! $this->deadlocks->isDeadlock($e)) {
                    throw $e;
                }
            }
        }
    }

    public function lockExpired(TenantContext $tenant, ClaimTarget $target, int $limit, ?array $tenants = null, array $excludeTenants = []): array
    {
        $this->requireTarget($target, ClaimTarget::Deliveries);

        return $this->hydrate($this->selectExpired($tenant, $target, $limit, $tenants, $excludeTenants));
    }

    public function lockExpiredInbox(TenantContext $tenant, int $limit, ?array $tenants = null, array $excludeTenants = []): array
    {
        return $this->hydrateInbox($this->selectExpired($tenant, ClaimTarget::Inbox, $limit, $tenants, $excludeTenants));
    }

    /**
     * @param  list<string>|null  $tenants
     * @param  list<string>  $excludeTenants
     * @return array<array-key, mixed>
     */
    private function selectExpired(TenantContext $tenant, ClaimTarget $target, int $limit, ?array $tenants, array $excludeTenants): array
    {
        $connection = $this->connection($tenant);

        if ($connection->transactionLevel() === 0) {
            throw new \LogicException('Expired leases can only be locked inside a transaction.');
        }

        $table = $this->table($connection, $target);
        $now = $this->dialects->for($connection)->dbNow();
        [$filter, $bindings] = $this->tenantFilter($tenants, $excludeTenants);

        $leased = $this->leasedStatus($target);

        return $connection->select(
            "SELECT * FROM {$table} WHERE status = '{$leased}' AND lease_expires_at < {$now}{$filter}"
                .' ORDER BY lease_expires_at LIMIT ? FOR UPDATE SKIP LOCKED',
            [...$bindings, $limit],
            false,
        );
    }

    protected function table(Connection $connection, ClaimTarget $target): string
    {
        return $connection->getTablePrefix().match ($target) {
            ClaimTarget::Deliveries => $this->tables->deliveries(),
            ClaimTarget::Inbox => $this->tables->inboxMessages(),
        };
    }

    /** What a claimed row's status is: a delivery is in flight, an inbox row is processing. */
    protected function leasedStatus(ClaimTarget $target): string
    {
        return match ($target) {
            ClaimTarget::Deliveries => 'in_flight',
            ClaimTarget::Inbox => 'processing',
        };
    }

    private function requireTarget(ClaimTarget $given, ClaimTarget $expected): void
    {
        if ($given !== $expected) {
            throw new \LogicException('Use claimInbox() and lockExpiredInbox() for inbox rows.');
        }
    }

    /**
     * @param  list<string>|null  $tenants
     * @param  list<string>  $excludeTenants
     * @param  list<string>|null  $sources  inbox only
     * @return array{string, list<string>} an SQL fragment starting with " AND", and its bindings
     */
    protected function tenantFilter(?array $tenants, array $excludeTenants, ?array $sources = null): array
    {
        $sql = '';
        $bindings = [];

        foreach ([['tenant_id', 'IN', $tenants ?? []], ['tenant_id', 'NOT IN', $excludeTenants], ['source', 'IN', $sources ?? []]] as [$column, $operator, $values]) {
            if ($values === []) {
                continue;
            }

            $sql .= " AND {$column} {$operator} (".$this->placeholders(count($values)).')';
            $bindings = [...$bindings, ...$values];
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

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<LeasedInboxMessage>
     */
    protected function hydrateInbox(array $rows): array
    {
        return array_values(array_map(function (mixed $row): LeasedInboxMessage {
            $row = (array) $row;

            return new LeasedInboxMessage(
                id: $this->text($row, 'id'),
                tenantId: $this->text($row, 'tenant_id'),
                source: $this->text($row, 'source'),
                eventType: $this->nullableText($row, 'event_type'),
                lease: new LeaseToken($this->text($row, 'lease_token')),
                leasedBy: $this->nullableText($row, 'leased_by') ?? '',
                attemptCount: $this->integer($row, 'attempt_count'),
                maxAttempts: $this->integer($row, 'max_attempts'),
                attemptStarted: $this->nullableText($row, 'attempt_started_at') !== null,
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
