<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

/** Where a message will be delivered. Phase 3 adds the planned deliveries. */
final readonly class DeliveryPlan
{
    public function __construct(
        public int $deliveryCount = 0,
    ) {}
}
