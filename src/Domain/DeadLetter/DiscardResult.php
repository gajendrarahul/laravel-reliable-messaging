<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\DeadLetter;

use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;

final readonly class DiscardResult
{
    /**
     * @param  int  $matched  how many deliveries were selected
     * @param  list<DeliveryId>  $discarded  those that will now never be sent
     */
    public function __construct(
        public int $matched,
        public array $discarded,
    ) {}

    /** Selected but no longer a dead letter. */
    public function skipped(): int
    {
        return $this->matched - count($this->discarded);
    }
}
