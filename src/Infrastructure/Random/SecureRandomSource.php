<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Random;

use Gajendrarahul\ReliableMessaging\Contracts\RandomSource;

final class SecureRandomSource implements RandomSource
{
    public function integer(int $min, int $max): int
    {
        return random_int($min, $max);
    }
}
