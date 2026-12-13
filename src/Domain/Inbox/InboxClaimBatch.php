<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;

/** Everything one inbox claim took. All rows share one lease token. */
final readonly class InboxClaimBatch
{
    /**
     * @param  list<LeasedInboxMessage>  $messages  oldest due first
     */
    public function __construct(
        public LeaseToken $lease,
        public array $messages,
    ) {}
}
