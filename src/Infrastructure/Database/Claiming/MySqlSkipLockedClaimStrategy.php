<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Claiming;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\DatabaseCapabilities;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\ReadsRows;

/**
 * docs/database/mysql-strategy.md, "Claim". MySQL has no UPDATE ... RETURNING,
 * so claiming takes three statements in one transaction. READ COMMITTED (set by
 * the transaction runner) keeps the scan from gap-locking out new deliveries.
 */
final class MySqlSkipLockedClaimStrategy extends SkipLockedClaimStrategy
{
    use ReadsRows;

    public function supports(DatabaseCapabilities $capabilities): bool
    {
        return $capabilities->driver === 'mysql';
    }

    protected function claimRows(TenantContext $tenant, ClaimTarget $target, ClaimRequest $request): array
    {
        $connection = $this->connection($tenant);
        $table = $this->table($connection, $target);
        $leased = $this->leasedStatus($target);
        $lease = new LeaseToken($this->ids->uuid4());
        [$filter, $filterBindings] = $this->tenantFilter($request->tenants, $request->excludeTenants, $target === ClaimTarget::Inbox ? $request->sources : null);

        $rows = $this->transactions->run($tenant, function () use ($connection, $table, $leased, $lease, $request, $filter, $filterBindings): array {
            $ids = array_map(
                fn (mixed $row): string => $this->text((array) $row, 'id'),
                $connection->select(
                    "SELECT id FROM {$table} WHERE status = 'pending' AND available_at <= UTC_TIMESTAMP(6){$filter}"
                        .' ORDER BY available_at LIMIT ? FOR UPDATE SKIP LOCKED',
                    [...$filterBindings, $request->batchSize],
                    false,
                ),
            );

            if ($ids === []) {
                return [];
            }

            $in = $this->placeholders(count($ids));

            // The status condition cannot fail while the rows are locked; it guards against bugs.
            $connection->update(
                "UPDATE {$table} SET status = '{$leased}', lease_token = ?, leased_by = ?,"
                    .' lease_expires_at = UTC_TIMESTAMP(6) + INTERVAL ? SECOND,'
                    .' claimed_at = UTC_TIMESTAMP(6), attempt_started_at = NULL, updated_at = UTC_TIMESTAMP(6)'
                    ." WHERE id IN ({$in}) AND status = 'pending'",
                [$lease->value, $request->workerId, $request->leaseSeconds, ...$ids],
            );

            return $connection->select(
                "SELECT * FROM {$table} WHERE id IN ({$in}) AND lease_token = ? ORDER BY available_at",
                [...$ids, $lease->value],
                false,
            );
        });

        return [$lease, array_values($rows)];
    }
}
