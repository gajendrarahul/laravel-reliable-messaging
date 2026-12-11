<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\AdaptiveSleep;
use PHPUnit\Framework\TestCase;

final class AdaptiveSleepTest extends TestCase
{
    public function test_it_doubles_up_to_the_maximum_while_idle(): void
    {
        $sleep = new AdaptiveSleep(250, 1500);

        self::assertSame([250, 500, 1000, 1500, 1500], [$sleep->next(), $sleep->next(), $sleep->next(), $sleep->next(), $sleep->next()]);
    }

    public function test_work_resets_it_to_the_minimum(): void
    {
        $sleep = new AdaptiveSleep(250, 1500);
        $sleep->next();
        $sleep->next();

        $sleep->reset();

        self::assertSame(250, $sleep->next());
    }
}
