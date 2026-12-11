<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Circuit;

/** A change of state caused by recording an outcome. */
enum CircuitTransition: string
{
    case Opened = 'opened';
    case HalfOpened = 'half_opened';
    case Closed = 'closed';
}
