<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/** The stored states of an inbox message (docs/architecture/architecture-overview.md, section 5). */
enum InboxStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Processed = 'processed';
    case DeadLettered = 'dead_lettered';
    case Skipped = 'skipped';
}
