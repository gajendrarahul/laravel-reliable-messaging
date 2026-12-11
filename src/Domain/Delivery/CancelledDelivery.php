<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;

final readonly class CancelledDelivery
{
    public function __construct(
        public DeliveryId $id,
        public MessageId $messageId,
    ) {}
}
