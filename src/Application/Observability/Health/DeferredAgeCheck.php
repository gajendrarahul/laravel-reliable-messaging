<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthThresholds;

/** Informational until OD-04 decides how long a delivery may be put off. */
final class DeferredAgeCheck implements HealthCheck
{
    public function __construct(
        private readonly HealthProbe $probe,
        private readonly HealthThresholds $thresholds,
    ) {}

    public function id(): string
    {
        return 'outbox.deferred_age';
    }

    public function run(HealthTarget $target): CheckResult
    {
        $age = $this->probe->oldestDeferredAge($target->scope, $target->tenants, $this->thresholds->tenantTimeoutSeconds) ?? 0;
        $limit = $this->thresholds->deferredAfterSeconds;

        return new CheckResult($this->id(), $age > $limit ? HealthStatus::Info : HealthStatus::Ok, $age, $limit, 'seconds');
    }
}
