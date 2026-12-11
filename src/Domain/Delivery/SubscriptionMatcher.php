<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;

/**
 * A subscription pattern is an exact event type ("order.placed"), a prefix
 * ("order.*", any depth below "order") or "*" for everything.
 */
final class SubscriptionMatcher
{
    public static function isValidPattern(string $pattern): bool
    {
        if ($pattern === '*') {
            return true;
        }

        try {
            new EventType(str_ends_with($pattern, '.*') ? substr($pattern, 0, -2) : $pattern);
        } catch (InvalidOutboxableEvent) {
            return false;
        }

        return true;
    }

    /**
     * @param  list<string>  $patterns
     */
    public function matches(array $patterns, EventType $type): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === '*' || $pattern === $type->value) {
                return true;
            }

            // The dot stays in the prefix, so "order.*" does not match "orders.x".
            if (str_ends_with($pattern, '.*') && str_starts_with($type->value, substr($pattern, 0, -1))) {
                return true;
            }
        }

        return false;
    }
}
