<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Infrastructure\Id\RamseyIdGenerator;
use PHPUnit\Framework\TestCase;

final class RamseyIdGeneratorTest extends TestCase
{
    public function test_it_makes_version_7_ids_that_sort_by_creation(): void
    {
        $generator = new RamseyIdGenerator;
        $ids = [];
        for ($i = 0; $i < 100; $i++) {
            $ids[] = $generator->uuid7();
        }

        $sorted = $ids;
        sort($sorted);

        self::assertSame($sorted, $ids);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $ids[0]);
    }

    public function test_it_makes_version_4_ids(): void
    {
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-/', (new RamseyIdGenerator)->uuid4());
    }
}
