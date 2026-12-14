<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;

final class DatabaseMigrationsCheck implements HealthCheck
{
    public function id(): string
    {
        return 'database.migrations';
    }

    public function run(HealthTarget $target): CheckResult
    {
        $facts = $target->facts();

        if ($facts->missingTables !== []) {
            return new CheckResult($this->id(), HealthStatus::Critical, detail: 'missing tables: '.implode(', ', $facts->missingTables));
        }

        if ($facts->missingIndexes !== []) {
            return new CheckResult($this->id(), HealthStatus::Critical, detail: 'missing claim indexes: '.implode(', ', $facts->missingIndexes));
        }

        return CheckResult::ok($this->id());
    }
}
