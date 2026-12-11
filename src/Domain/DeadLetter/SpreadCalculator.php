<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\DeadLetter;

/** Staggers replayed deliveries so a recovering endpoint is not hit by all of them at once. */
final class SpreadCalculator
{
    /**
     * @param  int  $index  which delivery, from 0
     * @param  int  $count  how many are being replayed
     * @param  int  $spreadSeconds  the time to spread them over
     * @return int how long this one waits: 0 for the first, always less than $spreadSeconds
     */
    public static function delaySeconds(int $index, int $count, int $spreadSeconds): int
    {
        return $count < 1 ? 0 : intdiv($index * $spreadSeconds, $count);
    }
}
