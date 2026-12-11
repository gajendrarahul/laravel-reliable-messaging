<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\DeliveryPlanner;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryPlan;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** Plans as usual, then runs a hook before the recorder writes anything. */
final class AfterPlanning implements DeliveryPlanner
{
    /**
     * @param  \Closure(): void  $then
     */
    public function __construct(
        private readonly DeliveryPlanner $planner,
        private readonly \Closure $then,
    ) {}

    public function plan(TenantContext $tenant, EventType $eventType): DeliveryPlan
    {
        $plan = $this->planner->plan($tenant, $eventType);
        ($this->then)();

        return $plan;
    }
}
