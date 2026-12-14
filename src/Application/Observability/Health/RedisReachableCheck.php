<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability\Health;

use Gajendrarahul\ReliableMessaging\Contracts\HealthCheck;
use Gajendrarahul\ReliableMessaging\Contracts\RedisPing;
use Gajendrarahul\ReliableMessaging\Domain\Observability\CheckResult;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\HealthTarget;

/** Redis is a wake-up hint only (ADR-016), so a failure here is never more than a WARNING. */
final class RedisReachableCheck implements HealthCheck
{
    public const TIMEOUT_SECONDS = 1;

    public function __construct(private readonly RedisPing $redis) {}

    public function id(): string
    {
        return 'redis.reachable';
    }

    public function run(HealthTarget $target): CheckResult
    {
        try {
            $reachable = $this->redis->ping(self::TIMEOUT_SECONDS);
        } catch (\Throwable) {
            $reachable = false;
        }

        return $reachable
            ? CheckResult::ok($this->id())
            : new CheckResult($this->id(), HealthStatus::Warning, detail: 'Redis does not answer; workers fall back to polling');
    }
}
