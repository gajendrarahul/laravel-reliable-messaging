<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;

final class DatabaseCertifiedCheck implements HealthCheck
{
    public function id(): string
    {
        return 'database.certified';
    }

    public function run(HealthTarget $target): CheckResult
    {
        $facts = $target->facts();

        // A server that is refused has its own check.
        if ($facts->capabilityProblem !== null || $facts->certified) {
            return CheckResult::ok($this->id(), $facts->driver.' '.$facts->version);
        }

        return new CheckResult($this->id(), HealthStatus::Warning, detail: $facts->driver.' '.$facts->version.' is not a certified version');
    }
}
