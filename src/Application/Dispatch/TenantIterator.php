<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;

/**
 * Round-robin over the tenants a worker serves, skipping filtered tenants and
 * those backing off after a failure.
 */
final class TenantIterator
{
    /** @var array<string, int> tenant id => monotonic time when it may run again */
    private array $blockedUntil = [];

    /** @var array<string, true> tenants to visit first in the next round */
    private array $first = [];

    /**
     * @param  list<string>  $only  empty means every tenant
     * @param  list<string>  $exclude
     */
    public function __construct(
        private readonly TenantDatabaseManager $manager,
        private readonly Clock $clock,
        private readonly int $backoffSeconds,
        private readonly array $only = [],
        private readonly array $exclude = [],
        private readonly int $shard = 0,
        private readonly int $shardCount = 1,
    ) {
        if ($shardCount < 1 || $shard < 0 || $shard >= $shardCount) {
            throw new \InvalidArgumentException('A tenant shard must satisfy 0 <= shard < count.');
        }
    }

    /**
     * One pass over the eligible tenants.
     *
     * @return \Generator<int, string>
     */
    public function round(): \Generator
    {
        $tenants = $this->manager->tenants();

        if ($this->first !== []) {
            $tenants = $this->reordered($tenants);
        }

        foreach ($tenants as $tenantId) {
            if ($this->isEligible($tenantId)) {
                yield $tenantId;
            }
        }
    }

    /** Moves a tenant with new work to the front of the next round. */
    public function prioritise(string $tenantId): void
    {
        $this->first[$tenantId] = true;
    }

    /**
     * Only a tenant the manager lists is ever served, whatever was asked for.
     *
     * @param  iterable<string>  $tenants
     * @return list<string>
     */
    private function reordered(iterable $tenants): array
    {
        $first = [];
        $rest = [];

        foreach ($tenants as $tenantId) {
            if (isset($this->first[$tenantId])) {
                $first[] = $tenantId;
            } else {
                $rest[] = $tenantId;
            }
        }

        $this->first = [];

        return [...$first, ...$rest];
    }

    public function markFailed(string $tenantId): void
    {
        $this->blockedUntil[$tenantId] = $this->clock->monotonicNanos() + $this->backoffSeconds * 1_000_000_000;
    }

    private function isEligible(string $tenantId): bool
    {
        if ($this->only !== [] && ! in_array($tenantId, $this->only, true)) {
            return false;
        }

        if (in_array($tenantId, $this->exclude, true)) {
            return false;
        }

        if (crc32($tenantId) % $this->shardCount !== $this->shard) {
            return false;
        }

        if (isset($this->blockedUntil[$tenantId])) {
            if ($this->clock->monotonicNanos() < $this->blockedUntil[$tenantId]) {
                return false;
            }

            unset($this->blockedUntil[$tenantId]);
        }

        return true;
    }
}
