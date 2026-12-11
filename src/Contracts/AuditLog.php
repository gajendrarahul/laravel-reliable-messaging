<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantAwareRepository;
use Gajendrarahul\ReliableMessaging\Domain\Audit\AuditEntry;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * @internal
 */
interface AuditLog extends TenantAwareRepository
{
    /** Appends in the caller's transaction, so the entry exists only if the action does. */
    public function record(TenantContext $tenant, AuditEntry $entry): void;
}
