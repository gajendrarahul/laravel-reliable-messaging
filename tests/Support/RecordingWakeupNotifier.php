<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\WakeupNotifier;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

final class RecordingWakeupNotifier implements WakeupNotifier
{
    /** @var list<string> tenant ids */
    public array $notified = [];

    public bool $fail = false;

    public function notify(TenantContext $tenant): void
    {
        $this->notified[] = $tenant->tenantId;

        if ($this->fail) {
            throw new \RuntimeException('Redis is down.');
        }
    }
}
