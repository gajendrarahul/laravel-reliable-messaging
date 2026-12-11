<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

enum DeliveryStatus: string
{
    case Pending = 'pending';
    case InFlight = 'in_flight';
    case Delivered = 'delivered';
    case DeadLettered = 'dead_lettered';
    case Cancelled = 'cancelled';
}
