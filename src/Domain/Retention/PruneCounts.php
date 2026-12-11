<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Retention;

/** What pruning removed. */
final readonly class PruneCounts
{
    public function __construct(
        public int $messages = 0,
        public int $deliveries = 0,
        public int $attempts = 0,
    ) {}

    public function plus(self $other): self
    {
        return new self(
            $this->messages + $other->messages,
            $this->deliveries + $other->deliveries,
            $this->attempts + $other->attempts,
        );
    }
}
