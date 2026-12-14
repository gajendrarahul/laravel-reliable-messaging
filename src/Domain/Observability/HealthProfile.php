<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Observability;

enum HealthProfile: string
{
    /** Every check. */
    case Full = 'full';

    /** What a web node that takes inbox traffic needs: the database answers, is writable and is migrated. */
    case Inbox = 'inbox';
}
