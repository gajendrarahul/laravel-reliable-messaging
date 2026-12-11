<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

/** What a worker claims. Inbox claiming is built with the inbox. */
enum ClaimTarget: string
{
    case Deliveries = 'deliveries';
    case Inbox = 'inbox';
}
