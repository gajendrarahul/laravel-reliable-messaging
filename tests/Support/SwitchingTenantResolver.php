<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\TenantContextMissing;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

final class SwitchingTenantResolver implements TenantConnectionResolver, TenantContextResolver
{
    public function current(): TenantContext
    {
        throw new TenantContextMissing('No tenant is active in this test.');
    }

    public function forInboundRequest(InboundRequest $request, SourceDefinition $source): ?TenantContext
    {
        return null;
    }

    public function connectionFor(string $tenantId): string
    {
        return 'tenant';
    }
}
