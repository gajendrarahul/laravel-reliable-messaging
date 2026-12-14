<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthThresholds;

/** Leases that ran out long ago: nothing is recovering them. */
final class ExpiredLeasesCheck implements HealthCheck
{
    private const LIMIT = 1000;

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
        return $this->direction.'.expired_leases';
    }

    public function run(HealthTarget $target): CheckResult
    {
        $grace = 5 * $this->thresholds->recoveryIntervalSeconds;
        $count = $this->probe->expiredLeases($target->scope, $this->direction, $target->tenants, $grace, self::LIMIT, $this->thresholds->tenantTimeoutSeconds);

        return new CheckResult(
            $this->id(),
            $count > 0 ? HealthStatus::Warning : HealthStatus::Ok,
            $count,
            0,
            'items',
            $count > 0 ? "expired for more than {$grace} seconds: is recovery running?" : null,
        );
    }
}
