<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline;

/** How a worker's handling of one delivery ended. */
enum DeliveryResult: string
{
    case Delivered = 'delivered';
    case Retry = 'retry';
    case Dead = 'dead';
    case Deferred = 'deferred';
    case Cancelled = 'cancelled';
    /** The lease was lost before sending, so nothing was sent. */
    case Skipped = 'skipped';
    /** The lease was lost while sending; the result was thrown away. */
    case Stale = 'stale';
    /** The outcome could not be stored. Lease recovery will take the delivery back. */
    case Unrecorded = 'unrecorded';
}
