<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Testing;

use Gajendrarahul\ReliableMessaging\Contracts\RandomSource;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** The same seed gives the same numbers, so retry delays can be asserted. */
final class SeededRandomSource implements RandomSource
{
    private readonly Randomizer $random;

    public function __construct(int $seed = 1)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    public function integer(int $min, int $max): int
    {
        return $this->random->getInt($min, $max);
    }
}
