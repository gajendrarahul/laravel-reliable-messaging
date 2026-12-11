<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Retention;

use Gajendrarahul\ReliableMessaging\Domain\Retention\PruneCounts;

final readonly class PruneReport
{
    /**
     * @param  PruneCounts  $counts  what was deleted, or on a dry run only how many messages would be
     * @param  bool  $stoppedEarly  time ran out with more left to delete
     */
    public function __construct(
        public PruneCounts $counts,
        public bool $stoppedEarly = false,
    ) {}
}
