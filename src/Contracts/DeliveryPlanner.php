<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryPlan;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * @internal
 */
interface DeliveryPlanner
{
    public function plan(TenantContext $tenant, EventType $eventType): DeliveryPlan;
}
