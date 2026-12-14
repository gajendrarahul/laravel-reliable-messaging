<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

/**
 * Whether Redis answers. Redis is only ever a wake-up hint (ADR-016). @internal
 *
 * The time allowed is a request, not a promise: the call is bounded by the connection's own
 * timeouts (`read_timeout` and `timeout` of the Redis connection in `config/database.php`).
 */
interface RedisPing
{
    public function ping(int $timeoutSeconds): bool;
}
