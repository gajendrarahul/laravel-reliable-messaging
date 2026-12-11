<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;

/** An in-flight delivery row, as read when it was claimed or found expired. */
final readonly class LeasedDelivery
{
    public function __construct(
        public DeliveryId $id,
        public string $tenantId,
        public MessageId $messageId,
        public EndpointId $endpointId,
        public LeaseToken $lease,
        public string $leasedBy,
        public int $attemptCount,
        public int $maxAttempts,
        public bool $attemptStarted,
        public int $endpointConfigVersion,
    ) {}
}
