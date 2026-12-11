<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Redis;

use Gajendrarahul\ReliableMessaging\Contracts\WakeupNotifier;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\RedisManager;
use Psr\Log\LoggerInterface;

/**
 * Wakes idle workers as soon as a message commits (ADR-016). Only a hint: a
 * lost one costs one poll interval, a spurious one an empty claim. Any Redis
 * error falls back to plain polling.
 *
 * Each notice goes on the tenant's own list, for workers pinned to tenants, and
 * on a shared list for the rest. The only content is the tenant id.
 */
final class RedisWakeupNotifier implements WakeupNotifier
{
    private const TTL_SECONDS = 60;

    /** The lists are trimmed, so they cannot grow while no worker is listening. */
    private const KEEP = 100;

    private const WARN_EVERY_NANOS = 60_000_000_000;

    private ?int $warnedAt = null;

    public function __construct(
        private readonly RedisManager $redis,
        private readonly string $connection,
        private readonly string $prefix,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
    ) {}

    public function notify(TenantContext $tenant): void
    {
        try {
            $redis = $this->connection();

            foreach ([$this->key($tenant->tenantId), $this->key(null)] as $key) {
                $redis->command('lpush', [$key, $tenant->tenantId]);
                $redis->command('ltrim', [$key, 0, self::KEEP - 1]);
                $redis->command('expire', [$key, self::TTL_SECONDS]);
            }
        } catch (\Throwable $e) {
            $this->warn($e);
        }
    }

    public function wait(?array $tenantIds, int $milliseconds): ?string
    {
        // BLPOP counts whole seconds, and zero would block for ever.
        $seconds = intdiv($milliseconds, 1000);

        if ($seconds < 1) {
            usleep($milliseconds * 1000);

            return null;
        }

        $keys = $tenantIds === null ? [$this->key(null)] : array_map($this->key(...), $tenantIds);

        try {
            $reply = $this->connection()->command('blpop', [...$keys, $seconds]);
        } catch (\Throwable $e) {
            $this->warn($e);
            usleep($milliseconds * 1000);

            return null;
        }

        // [key, value], or nothing after the timeout.
        $tenant = is_array($reply) ? array_values($reply)[1] ?? null : null;

        return is_string($tenant) ? $tenant : null;
    }

    private function key(?string $tenantId): string
    {
        return $this->prefix.'wake'.($tenantId === null ? '' : ':'.$tenantId);
    }

    private function connection(): Connection
    {
        return $this->redis->connection($this->connection);
    }

    /** At most once a minute: an outage must not flood the log. */
    private function warn(\Throwable $e): void
    {
        $now = $this->clock->monotonicNanos();

        if ($this->warnedAt !== null && $now - $this->warnedAt < self::WARN_EVERY_NANOS) {
            return;
        }

        $this->warnedAt = $now;
        $this->logger->warning('messaging.wakeup_unavailable', ['exception' => $e::class]);
    }
}
