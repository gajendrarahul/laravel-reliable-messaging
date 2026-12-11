<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Wakeup;

use Gajendrarahul\ReliableMessaging\Contracts\WakeupNotifier;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** Used without Redis: workers find new work by polling. */
final class NullWakeupNotifier implements WakeupNotifier
{
    public function notify(TenantContext $tenant): void {}

    public function wait(?array $tenantIds, int $milliseconds): ?string
    {
        usleep($milliseconds * 1000);

        return null;
    }
}
