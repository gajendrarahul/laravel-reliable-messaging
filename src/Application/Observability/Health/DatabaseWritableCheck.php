<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;

final class DatabaseWritableCheck implements HealthCheck
{
    public function id(): string
    {
        return 'database.writable';
    }

    public function run(HealthTarget $target): CheckResult
    {
        if ($target->facts()->readOnly) {
            return new CheckResult($this->id(), HealthStatus::Critical, detail: 'the server is read-only: a replica, or in recovery');
        }

        return CheckResult::ok($this->id());
    }
}
