<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Claiming;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimBatch;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\DatabaseCapabilities;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\ReadsRows;

/** docs/database/postgresql-strategy.md, "Claim (deliveries)". */
final class PostgresSkipLockedClaimStrategy extends SkipLockedClaimStrategy
{
    use ReadsRows;

    public function supports(DatabaseCapabilities $capabilities): bool
    {
        return $capabilities->driver === 'pgsql';
    }

    public function claim(TenantContext $tenant, ClaimTarget $target, ClaimRequest $request): ClaimBatch
    {
        $connection = $this->connection($tenant);
        $table = $this->table($connection, $target);
        $lease = new LeaseToken($this->ids->uuid4());
        [$filter, $filterBindings] = $this->tenantFilter($request->tenants, $request->excludeTenants);

        $sql = <<<SQL
            WITH candidate AS (
                SELECT id
                FROM {$table}
                WHERE status = 'pending'
                  AND available_at <= now(){$filter}
                ORDER BY available_at
                LIMIT ?
                FOR UPDATE SKIP LOCKED
            )
            UPDATE {$table} d
            SET status = 'in_flight',
                lease_token = ?,
                lease_expires_at = now() + make_interval(secs => ?),
                leased_by = ?,
                claimed_at = now(),
                attempt_started_at = NULL,
                updated_at = now()
            FROM candidate
            WHERE d.id = candidate.id
            RETURNING d.*
            SQL;
        $bindings = [...$filterBindings, $request->batchSize, $lease->value, $request->leaseSeconds, $request->workerId];

        $rows = $this->transactions->run($tenant, function () use ($connection, $sql, $bindings): array {
            $rows = $connection->select($sql, $bindings, false);
            $connection->recordsHaveBeenModified($rows !== []);

            return $rows;
        });

        // RETURNING promises no order.
        usort($rows, fn (mixed $a, mixed $b): int => $this->time((array) $a, 'available_at') <=> $this->time((array) $b, 'available_at'));

        return new ClaimBatch($lease, $this->hydrate($rows));
    }
}
