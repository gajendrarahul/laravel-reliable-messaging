<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/** Where to read one value of an inbound request. */
enum ValueFrom: string
{
    case Header = 'header';
    case PayloadPath = 'payload_path';
}
