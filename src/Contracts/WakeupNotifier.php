<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Tells idle workers there is new work. Best effort: workers also poll.
 *
 * @internal
 */
interface WakeupNotifier
{
    public function notify(TenantContext $tenant): void;

    /**
     * Sleeps for up to $milliseconds, returning early when there is news.
     *
     * @param  list<string>|null  $tenantIds  only listen for these tenants; null means any
     * @return string|null the tenant with new work, or null after sleeping
     */
    public function wait(?array $tenantIds, int $milliseconds): ?string;
}
