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

    /** @var list<array{?list<string>, int}> every wait: the tenants listened for, and for how long */
    public array $waits = [];

    /** @var (\Closure(): ?string)|null what a wait returns, without sleeping */
    public ?\Closure $onWait = null;

    public function notify(TenantContext $tenant): void
    {
        $this->notified[] = $tenant->tenantId;

        if ($this->fail) {
            throw new \RuntimeException('Redis is down.');
        }
    }

    public function wait(?array $tenantIds, int $milliseconds): ?string
    {
        $this->waits[] = [$tenantIds, $milliseconds];

        return $this->onWait === null ? null : ($this->onWait)();
    }
}
