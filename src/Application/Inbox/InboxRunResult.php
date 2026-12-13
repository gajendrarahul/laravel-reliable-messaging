<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Inbox;

/** How a worker's handling of one inbox message ended. */
enum InboxRunResult: string
{
    case Processed = 'processed';
    case Retry = 'retry';
    case Dead = 'dead';
    /** There was no processor and the policy is to skip. */
    case Skipped = 'skipped';
    /** The lease was lost before the processor ran, so it did not. */
    case Lost = 'lost';
    /** The outcome could not be stored. Lease recovery will take the message back. */
    case Unrecorded = 'unrecorded';
}
