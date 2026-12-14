<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitSettings;
use PHPUnit\Framework\TestCase;

final class CooldownSequenceTest extends TestCase
{
    public function test_the_default_cooldown_doubles_and_stops_at_the_cap(): void
    {
        $settings = new CircuitSettings(true, 5, 60, 900, 120);

        self::assertSame([60, 120, 240, 480, 900, 900, 900], array_map($settings->cooldownSeconds(...), [1, 2, 3, 4, 5, 6, 7]));
    }

    public function test_a_huge_number_of_trips_neither_overflows_nor_exceeds_the_cap(): void
    {
        $settings = new CircuitSettings(true, 5, 60, 900, 120);

        self::assertSame(900, $settings->cooldownSeconds(100));
        self::assertSame(900, $settings->cooldownSeconds(PHP_INT_MAX));
    }

    public function test_the_first_cooldown_is_never_below_open_seconds_even_for_zero_trips(): void
    {
        $settings = new CircuitSettings(true, 5, 60, 900, 120);

        self::assertSame(60, $settings->cooldownSeconds(0));
    }

    public function test_the_cap_may_equal_the_first_cooldown(): void
    {
        $settings = new CircuitSettings(true, 3, 30, 30, 10);

        self::assertSame([30, 30, 30], array_map($settings->cooldownSeconds(...), [1, 2, 3]));
    }
}
