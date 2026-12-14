<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthThresholds;

/** The oldest item that is due and has not been claimed. */
final class BacklogAgeCheck implements HealthCheck
{
    /**
     * @param  HealthProbe::OUTBOX|HealthProbe::INBOX  $direction
     */
    public function __construct(
        private readonly HealthProbe $probe,
        private readonly HealthThresholds $thresholds,
        private readonly string $direction,
    ) {}

    public function id(): string
    {
        return $this->direction.'.backlog_age';
    }

    public function run(HealthTarget $target): CheckResult
    {
        $age = $this->probe->oldestPendingAge($target->scope, $this->direction, $target->tenants, $this->thresholds->tenantTimeoutSeconds) ?? 0;
        $max = $this->thresholds->maxBacklogAgeSeconds;
        $status = match (true) {
            $age > $max * 2 => HealthStatus::Critical,
            $age > $max => HealthStatus::Warning,
            default => HealthStatus::Ok,
        };

        return new CheckResult($this->id(), $status, $age, $max, 'seconds');
    }
}
