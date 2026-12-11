<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Retry;

/** Try again after a delay, or give up. */
final readonly class RetryDecision
{
    private function __construct(
        public ?int $delaySeconds,
        public ?string $deadLetterReason,
    ) {}

    public static function retry(int $delaySeconds): self
    {
        if ($delaySeconds < 0) {
            throw new \InvalidArgumentException('A retry delay cannot be negative.');
        }

        return new self($delaySeconds, null);
    }

    public static function deadLetter(string $reason): self
    {
        return new self(null, $reason);
    }

    public function retries(): bool
    {
        return $this->delaySeconds !== null;
    }
}
