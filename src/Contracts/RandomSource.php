<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

/**
 * Where retry jitter comes from, so tests can make it repeatable.
 *
 * @internal
 */
interface RandomSource
{
    /** A uniformly distributed whole number from $min to $max, both included. */
    public function integer(int $min, int $max): int;
}
