<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

/** What a recovery run did, per tenant. */
final class RecoveryCounts
{
    public const RELEASED = 'released';

    public const RETRIED = 'retried';

    public const DEAD = 'dead';

    public const SETTLED = 'settled';

    private const EMPTY = [self::RELEASED => 0, self::RETRIED => 0, self::DEAD => 0, self::SETTLED => 0];

    /** @var array<string, array{released: int, retried: int, dead: int, settled: int}> */
    private array $tenants = [];

    /**
     * @param  self::RELEASED|self::RETRIED|self::DEAD|self::SETTLED  $what
     */
    public function add(string $tenantId, string $what, int $count = 1): void
    {
        $row = $this->tenants[$tenantId] ?? self::EMPTY;
        $row[$what] += $count;
        $this->tenants[$tenantId] = $row;
    }

    public function merge(self $other): void
    {
        foreach ($other->tenants as $tenantId => $row) {
            foreach ($row as $what => $count) {
                $this->add((string) $tenantId, $what, $count);
            }
        }
    }

    /**
     * @return array<string, array{released: int, retried: int, dead: int, settled: int}>
     */
    public function byTenant(): array
    {
        ksort($this->tenants);

        return $this->tenants;
    }

    /**
     * @param  self::RELEASED|self::RETRIED|self::DEAD|self::SETTLED  $what
     */
    public function total(string $what): int
    {
        return array_sum(array_column($this->tenants, $what));
    }

    public function isEmpty(): bool
    {
        return $this->tenants === [];
    }
}
