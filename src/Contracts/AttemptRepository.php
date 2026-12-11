<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantAwareRepository;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Append-only.
 *
 * @internal
 */
interface AttemptRepository extends TenantAwareRepository
{
    /**
     * Adds the row in the caller's transaction, after the delivery has been
     * updated. A second row for the same attempt number is a unique violation.
     */
    public function record(TenantContext $tenant, AttemptRecord $attempt): void;
}
