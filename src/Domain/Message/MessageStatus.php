<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Message;

enum MessageStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case DeadLettered = 'dead_lettered';
    case NoDestinations = 'no_destinations';
}
