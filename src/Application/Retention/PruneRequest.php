<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Retention;

/** What to prune. */
final readonly class PruneRequest
{
    public const MAX_CHUNK = 10_000;

    /**
     * @param  int  $deliveredDays  delete messages that finished more than this long ago
     * @param  int|null  $deadLetterDays  the same for dead-lettered ones; null keeps them all
     * @param  int  $chunk  how many messages one transaction deletes
     * @param  int  $sleepMs  the pause between transactions
     */
    public function __construct(
        public int $deliveredDays,
        public ?int $deadLetterDays = null,
        public int $chunk = 1000,
        public int $sleepMs = 50,
        public bool $dryRun = false,
    ) {
        if ($deliveredDays < 0 || ($deadLetterDays !== null && $deadLetterDays < 0)) {
            throw new \InvalidArgumentException('An age in days cannot be negative.');
        }

        if ($chunk < 1 || $chunk > self::MAX_CHUNK) {
            throw new \InvalidArgumentException('The chunk size must be between 1 and '.self::MAX_CHUNK.'.');
        }

        if ($sleepMs < 0) {
            throw new \InvalidArgumentException('The pause cannot be negative.');
        }
    }
}
