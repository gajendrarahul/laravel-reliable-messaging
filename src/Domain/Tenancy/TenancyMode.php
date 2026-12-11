<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Tenancy;

enum TenancyMode: string
{
    case Single = 'single';
    case Shared = 'shared';
    case Separate = 'separate';
}
