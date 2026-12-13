<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/** What the default tenant resolver reads to find the tenant of an inbound request. Routing data only. */
enum TenantFrom: string
{
    case Route = 'route';
    case Host = 'host';
    case Fixed = 'fixed';
}
