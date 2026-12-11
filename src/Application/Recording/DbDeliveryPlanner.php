<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Recording;

use Gajendrarahul\ReliableMessaging\Contracts\DeliveryPlanner;
use Gajendrarahul\ReliableMessaging\Contracts\EndpointRepository;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryPlan;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Plans from the tenant's endpoints as they are now. Nothing is cached, so a
 * change to an endpoint applies to the next message.
 */
final class DbDeliveryPlanner implements DeliveryPlanner
{
    public function __construct(
        private readonly EndpointRepository $endpoints,
        private readonly IdGenerator $ids,
        private readonly int $defaultMaxAttempts,
    ) {}

    public function plan(TenantContext $tenant, EventType $eventType): DeliveryPlan
    {
        return DeliveryPlan::for(
            $eventType,
            $this->endpoints->subscriptions($tenant),
            $this->defaultMaxAttempts,
            fn (): DeliveryId => new DeliveryId($this->ids->uuid7()),
        );
    }
}
