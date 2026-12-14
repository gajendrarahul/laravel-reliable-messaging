<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;

/** `SELECT 1` within two seconds. The exception's class is reported, never its message, which may hold credentials. */
final class DatabaseReachableCheck implements HealthCheck
{
    public const TIMEOUT_SECONDS = 2;

    public function __construct(private readonly HealthProbe $probe) {}

    public function id(): string
    {
        return 'database.reachable';
    }

    public function run(HealthTarget $target): CheckResult
    {
        try {
            $this->probe->ping($target->scope, self::TIMEOUT_SECONDS);
        } catch (\Throwable $e) {
            return new CheckResult($this->id(), HealthStatus::Critical, detail: 'the database did not answer ('.$e::class.')');
        }

        return CheckResult::ok($this->id());
    }
}
