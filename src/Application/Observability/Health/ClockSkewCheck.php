<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;

final class ClockSkewCheck implements HealthCheck
{
    public const WARN_SECONDS = 30;

    public function id(): string
    {
        return 'clock.skew';
    }

    public function run(HealthTarget $target): CheckResult
    {
        $skew = round($target->facts()->clockSkewSeconds, 1);
        $status = $skew > self::WARN_SECONDS ? HealthStatus::Warning : HealthStatus::Ok;

        return new CheckResult($this->id(), $status, $skew, self::WARN_SECONDS, 'seconds', $status === HealthStatus::Ok ? null : 'this host and the database disagree about the time');
    }
}
