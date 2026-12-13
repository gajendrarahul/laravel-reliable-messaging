<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\TenantFrom;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Illuminate\Database\ConnectionResolverInterface;

/** Single-tenant mode: always the "default" tenant on the LRM connection. */
final class SingleTenantResolver implements TenantContextResolver
{
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly ?string $connection,
    ) {}

    public function current(): TenantContext
    {
        return new TenantContext(
            TenantContext::DEFAULT_TENANT,
            $this->connection ?? (string) $this->connections->getDefaultConnection(),
        );
    }

    /**
     * The default tenant, unless the source names a tenant of its own ("fixed:acme"). Nothing the
     * sender controls is used: not the route, which a single-tenant application does not have a
     * tenant in, and never the body.
     */
    public function forInboundRequest(InboundRequest $request, SourceDefinition $source): TenantContext
    {
        $current = $this->current();

        return $source->tenantFrom === TenantFrom::Fixed && $source->fixedTenant !== null
            ? new TenantContext($source->fixedTenant, $current->connectionName)
            : $current;
    }
}
