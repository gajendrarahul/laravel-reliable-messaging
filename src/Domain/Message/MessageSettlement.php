<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Message;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryStatus;

/** A message's status follows from its deliveries (docs/architecture/message-lifecycle.md). */
final class MessageSettlement
{
    /**
     * @param  list<DeliveryStatus>  $statuses  every status present among the message's deliveries
     */
    public static function statusFor(array $statuses): MessageStatus
    {
        if (in_array(DeliveryStatus::Pending, $statuses, true) || in_array(DeliveryStatus::InFlight, $statuses, true)) {
            return MessageStatus::Pending;
        }

        return in_array(DeliveryStatus::DeadLettered, $statuses, true)
            ? MessageStatus::DeadLettered
            : MessageStatus::Completed;
    }
}
