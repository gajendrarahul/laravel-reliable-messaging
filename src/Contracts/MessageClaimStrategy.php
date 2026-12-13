<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimBatch;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxClaimBatch;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\LeasedInboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Takes ownership of rows. The tenant context chooses the connection; which
 * tenants' rows are taken is decided by the filters.
 *
 * @internal
 */
interface MessageClaimStrategy
{
    /**
     * Leases due rows in its own short transaction. Rows locked by others are
     * skipped, never waited for.
     */
    public function claim(TenantContext $tenant, ClaimTarget $target, ClaimRequest $request): ClaimBatch;

    /**
     * Locks rows whose lease has expired, skipping locked ones. Must run inside
     * the caller's transaction.
     *
     * @param  list<string>|null  $tenants  null means every tenant
     * @param  list<string>  $excludeTenants
     * @return list<LeasedDelivery> longest expired first
     */
    public function lockExpired(TenantContext $tenant, ClaimTarget $target, int $limit, ?array $tenants = null, array $excludeTenants = []): array;

    /**
     * The same claim for inbox rows: `pending` becomes `processing`. The SQL is
     * the delivery claim's, with the inbox's table and status.
     */
    public function claimInbox(TenantContext $tenant, ClaimRequest $request): InboxClaimBatch;

    /**
     * The same lock for inbox rows whose lease has expired. Must run inside the
     * caller's transaction.
     *
     * @param  list<string>|null  $tenants  null means every tenant
     * @param  list<string>  $excludeTenants
     * @return list<LeasedInboxMessage> longest expired first
     */
    public function lockExpiredInbox(TenantContext $tenant, int $limit, ?array $tenants = null, array $excludeTenants = []): array;
}
