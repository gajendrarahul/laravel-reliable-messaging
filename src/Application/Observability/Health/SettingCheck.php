<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;

/** A check on the configuration, not on the database: it reports a choice the operator made. */
final class SettingCheck implements HealthCheck
{
    public function __construct(
        private readonly string $id,
        private readonly bool $triggered,
        private readonly HealthStatus $whenTriggered,
        private readonly string $detail,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function run(HealthTarget $target): CheckResult
    {
        return $this->triggered
            ? new CheckResult($this->id, $this->whenTriggered, detail: $this->detail)
            : CheckResult::ok($this->id);
    }
}
