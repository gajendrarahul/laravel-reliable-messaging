<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\TenantContextMissing;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** The tenant is whoever the current request's X-Tenant header names. Keeps nothing between calls. */
final class HeaderTenantResolver implements TenantConnectionResolver, TenantContextResolver
{
    public function current(): TenantContext
    {
        $tenant = request()->header('X-Tenant');

        if (! is_string($tenant) || $tenant === '') {
            throw new TenantContextMissing('The request names no tenant.');
        }

        return new TenantContext($tenant, 'lrm');
    }

    public function forInboundRequest(InboundRequest $request, SourceDefinition $source): ?TenantContext
    {
        return null;
    }

    public function connectionFor(string $tenantId): string
    {
        return 'lrm';
    }
}
