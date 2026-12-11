<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\DeadLetter;

use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;

/** A dead letter that is locked and about to be replayed or discarded. */
final readonly class DeadDelivery
{
    public function __construct(
        public DeliveryId $id,
        public MessageId $messageId,
        public EndpointId $endpointId,
        public ?string $failureCode,
    ) {}
}
