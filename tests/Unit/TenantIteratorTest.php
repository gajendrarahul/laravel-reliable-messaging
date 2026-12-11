<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\TenantIterator;
use Gajendrarahul\ReliableMessaging\Tests\Support\FrozenClock;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTenantManager;
use PHPUnit\Framework\TestCase;

final class TenantIteratorTest extends TestCase
{
    private const TENANTS = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'];

    public function test_every_round_visits_each_tenant_once_in_order(): void
    {
        $iterator = $this->iterator();

        $rounds = [$this->round($iterator), $this->round($iterator)];

        self::assertSame([self::TENANTS, self::TENANTS], $rounds);
    }

    public function test_only_and_exclude_filter_the_tenants(): void
    {
        $manager = new RecordingTenantManager(self::TENANTS);

        self::assertSame(['b', 'd'], $this->round(new TenantIterator($manager, new FrozenClock, 60, only: ['d', 'b', 'unknown'])));
        self::assertSame(['c', 'd', 'e', 'f', 'g', 'h'], $this->round(new TenantIterator($manager, new FrozenClock, 60, exclude: ['a', 'b'])));
    }

    public function test_shards_split_the_tenants_without_overlap(): void
    {
        $manager = new RecordingTenantManager(self::TENANTS);
        $seen = [];

        for ($shard = 0; $shard < 3; $shard++) {
            foreach ($this->round(new TenantIterator($manager, new FrozenClock, 60, shard: $shard, shardCount: 3)) as $id) {
                self::assertSame($shard, crc32($id) % 3);
                $seen[] = $id;
            }
        }

        sort($seen);
        self::assertSame(self::TENANTS, $seen);
    }

    public function test_a_failed_tenant_is_skipped_until_its_backoff_ends(): void
    {
        $clock = new FrozenClock;
        $iterator = $this->iterator($clock);
        $iterator->markFailed('a');

        $clock->advance(59);
        self::assertNotContains('a', $this->round($iterator));

        $clock->advance(1);
        self::assertContains('a', $this->round($iterator));
    }

    public function test_a_prioritised_tenant_goes_first_in_the_next_round_only(): void
    {
        $iterator = $this->iterator();
        $iterator->prioritise('f');
        $iterator->prioritise('unknown');

        self::assertSame(['f', 'a', 'b', 'c', 'd', 'e', 'g', 'h'], $this->round($iterator));
        self::assertSame(self::TENANTS, $this->round($iterator));
    }

    public function test_an_impossible_shard_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new TenantIterator(new RecordingTenantManager, new FrozenClock, 60, shard: 3, shardCount: 3);
    }

    private function iterator(?FrozenClock $clock = null): TenantIterator
    {
        return new TenantIterator(new RecordingTenantManager(self::TENANTS), $clock ?? new FrozenClock, 60);
    }

    /**
     * @return list<string>
     */
    private function round(TenantIterator $iterator): array
    {
        return iterator_to_array($iterator->round(), false);
    }
}
