<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\DeadLetter;

use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;

final readonly class ReplayResult
{
    /**
     * @param  int  $matched  how many deliveries were selected
     * @param  list<DeliveryId>  $replayed  those put back in the queue
     * @param  int  $archivedEndpoint  left alone because their endpoint is archived
     */
    public function __construct(
        public int $matched,
        public array $replayed,
        public int $archivedEndpoint = 0,
    ) {}

    /** Selected but not replayed, usually because someone else got there first. */
    public function skipped(): int
    {
        return $this->matched - count($this->replayed);
    }
}
