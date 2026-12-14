<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Redis;

use Gajendrarahul\ReliableMessaging\Contracts\RedisPing;
use Illuminate\Redis\RedisManager;

/** `PING` on the connection LRM uses for wake-ups. */
final class RedisPingProbe implements RedisPing
{
    public function __construct(
        private readonly RedisManager $redis,
        private readonly string $connection,
    ) {}

    public function ping(int $timeoutSeconds): bool
    {
        try {
            $this->redis->connection($this->connection)->ping();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
