<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts\Tenancy;

use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Runs work with a tenant activated, and deactivates it afterwards whatever
 * happens.
 *
 * @internal
 */
interface TenantActivation
{
    /**
     * @template T
     *
     * @param  callable(TenantContext): T  $work
     * @return T
     */
    public function run(TenantContext $tenant, callable $work): mixed;
}
