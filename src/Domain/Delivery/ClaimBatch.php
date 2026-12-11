<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;

/** Everything one claim took. All rows share one lease token. */
final readonly class ClaimBatch
{
    /**
     * @param  list<LeasedDelivery>  $deliveries  oldest due first
     */
    public function __construct(
        public LeaseToken $lease,
        public array $deliveries,
    ) {}
}
