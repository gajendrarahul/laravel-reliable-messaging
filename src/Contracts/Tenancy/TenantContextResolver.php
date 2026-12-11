<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts\Tenancy;

use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\TenantContextMissing;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

interface TenantContextResolver
{
    /**
     * @throws TenantContextMissing when tenancy is required and none is active
     */
    public function current(): TenantContext;

    /**
     * Use routing data only (route parameters, host). Implementations must not
     * read the body. Return null for an unknown tenant (HTTP 404).
     */
    public function forInboundRequest(InboundRequest $request, SourceDefinition $source): ?TenantContext;
}
