<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

/** How long an idle worker waits: doubles while there is nothing to do. */
final class AdaptiveSleep
{
    private int $next;

    public function __construct(
        private readonly int $minMs,
        private readonly int $maxMs,
    ) {
        $this->next = $minMs;
    }

    /** The milliseconds to wait now. */
    public function next(): int
    {
        $current = $this->next;
        $this->next = min($this->maxMs, $current * 2);

        return $current;
    }

    /** Call when there was work. */
    public function reset(): void
    {
        $this->next = $this->minMs;
    }
}
