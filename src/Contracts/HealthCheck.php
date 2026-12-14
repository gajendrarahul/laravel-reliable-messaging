<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;

/**
 * One health check. It reports a result, and throws only for a fault of its own.
 *
 * @internal
 */
interface HealthCheck
{
    /** A stable id such as `outbox.backlog_age`. */
    public function id(): string;

    public function run(HealthTarget $target): CheckResult;
}
