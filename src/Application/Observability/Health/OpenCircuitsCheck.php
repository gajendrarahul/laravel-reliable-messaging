<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthThresholds;

final class OpenCircuitsCheck implements HealthCheck
{
    public function __construct(
        private readonly HealthProbe $probe,
        private readonly HealthThresholds $thresholds,
    ) {}

    public function id(): string
    {
        return 'circuits.open';
    }

    public function run(HealthTarget $target): CheckResult
    {
        $max = $this->thresholds->maxOpenCircuits;
        $count = $this->probe->openCircuits($target->scope, $target->tenants, $max + 1, $this->thresholds->tenantTimeoutSeconds);

        return new CheckResult($this->id(), $count > $max ? HealthStatus::Warning : HealthStatus::Ok, $count, $max, 'circuits');
    }
}
