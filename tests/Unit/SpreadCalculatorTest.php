<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\SpreadCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpreadCalculatorTest extends TestCase
{
    /**
     * @return array<string, array{int, int, list<int>}> deliveries, seconds, waits
     */
    public static function spreads(): array
    {
        return [
            'no spread' => [3, 0, [0, 0, 0]],
            'one delivery' => [1, 60, [0]],
            'evenly' => [4, 60, [0, 15, 30, 45]],
            'more deliveries than seconds' => [6, 3, [0, 0, 1, 1, 2, 2]],
            'fewer deliveries than seconds' => [3, 10, [0, 3, 6]],
        ];
    }

    /**
     * @param  list<int>  $waits
     */
    #[DataProvider('spreads')]
    public function test_it_staggers_deliveries_across_the_time(int $count, int $seconds, array $waits): void
    {
        $actual = array_map(
            static fn (int $index): int => SpreadCalculator::delaySeconds($index, $count, $seconds),
            range(0, $count - 1),
        );

        self::assertSame($waits, $actual);
    }

    public function test_nothing_to_spread(): void
    {
        self::assertSame(0, SpreadCalculator::delaySeconds(0, 0, 60));
    }
}
