<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\SubscriptionMatcher;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubscriptionMatcherTest extends TestCase
{
    /**
     * @return array<string, array{list<string>, string, bool}>
     */
    public static function cases(): array
    {
        return [
            'exact' => [['order.placed'], 'order.placed', true],
            'exact, other type' => [['order.placed'], 'order.paid', false],
            'exact is not a prefix' => [['order'], 'order.placed', false],
            'prefix' => [['order.*'], 'order.placed', true],
            'prefix, any depth' => [['order.*'], 'order.item.added', true],
            'prefix needs the dot' => [['order.*'], 'orders.x', false],
            'prefix does not match its stem' => [['order.*'], 'order', false],
            'everything' => [['*'], 'anything.at_all', true],
            'any one of several' => [['invoice.paid', 'order.*'], 'order.placed', true],
            'no patterns' => [[], 'order.placed', false],
        ];
    }

    /**
     * @param  list<string>  $patterns
     */
    #[DataProvider('cases')]
    public function test_matching(array $patterns, string $type, bool $expected): void
    {
        self::assertSame($expected, (new SubscriptionMatcher)->matches($patterns, new EventType($type)));
    }

    public function test_only_the_three_pattern_forms_are_valid(): void
    {
        foreach (['*', 'order.placed', 'order.*', 'order.item.*'] as $valid) {
            self::assertTrue(SubscriptionMatcher::isValidPattern($valid), $valid);
        }

        foreach (['', '.*', '**', 'order*', '*.placed', 'order.*.added', 'Order.*'] as $invalid) {
            self::assertFalse(SubscriptionMatcher::isValidPattern($invalid), $invalid);
        }
    }
}
