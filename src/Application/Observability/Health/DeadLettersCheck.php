<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthThresholds;

final class DeadLettersCheck implements HealthCheck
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
        return $this->direction.'.dead_letters';
    }

    public function run(HealthTarget $target): CheckResult
    {
        $max = $this->thresholds->maxDeadLetters;
        // Counting stops one past the threshold: the exact total does not change the verdict.
        $count = $this->probe->deadLetters($target->scope, $this->direction, $target->tenants, $max + 1, $this->thresholds->tenantTimeoutSeconds);

        return new CheckResult($this->id(), $count > $max ? HealthStatus::Warning : HealthStatus::Ok, $count, $max, 'items');
    }
}
