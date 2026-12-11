<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Tells idle workers there is new work. Best effort: workers also poll.
 *
 * @internal
 */
interface WakeupNotifier
{
    public function notify(TenantContext $tenant): void;
}
