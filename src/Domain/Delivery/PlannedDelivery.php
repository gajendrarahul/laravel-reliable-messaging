<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;

final readonly class PlannedDelivery
{
    public function __construct(
        public DeliveryId $id,
        public EndpointId $endpointId,
        public int $maxAttempts,
        public int $endpointConfigVersion,
    ) {}
}
