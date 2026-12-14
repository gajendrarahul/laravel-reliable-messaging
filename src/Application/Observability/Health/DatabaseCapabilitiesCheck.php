<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;

final class DatabaseCapabilitiesCheck implements HealthCheck
{
    public function id(): string
    {
        return 'database.capabilities';
    }

    public function run(HealthTarget $target): CheckResult
    {
        $facts = $target->facts();

        if ($facts->capabilityProblem !== null) {
            return new CheckResult($this->id(), HealthStatus::Critical, detail: $facts->capabilityProblem);
        }

        return CheckResult::ok($this->id(), $facts->driver.' '.$facts->version);
    }
}
