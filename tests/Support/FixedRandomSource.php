<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Contracts\RandomSource;

/** Always the largest value, or always the smallest, so delays can be predicted. */
final class FixedRandomSource implements RandomSource
{
    public function __construct(private readonly bool $largest = true) {}

    public function integer(int $min, int $max): int
    {
        return $this->largest ? $max : $min;
    }
}
