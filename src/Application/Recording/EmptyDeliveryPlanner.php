<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Recording;

use Gajendrarahul\ReliableMessaging\Contracts\DeliveryPlanner;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryPlan;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** Plans nothing. Replaced in Phase 3, when endpoints exist. */
final class EmptyDeliveryPlanner implements DeliveryPlanner
{
    public function plan(TenantContext $tenant, EventType $eventType): DeliveryPlan
    {
        return new DeliveryPlan;
    }
}
