<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts\Tenancy;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnknownTenant;

interface TenantConnectionResolver
{
    /**
     * @throws UnknownTenant
     */
    public function connectionFor(string $tenantId): string;
}
