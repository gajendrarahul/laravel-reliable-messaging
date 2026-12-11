<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * @internal
 */
interface ClaimStrategyFactory
{
    /**
     * @throws UnsupportedDatabase when the tenant's server cannot claim safely. There is no fallback.
     */
    public function for(TenantContext $tenant): MessageClaimStrategy;
}
