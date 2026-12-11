<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryResult;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;

/** The last step before I/O: count the attempt and renew the lease. */
final class BeginAttempt implements Stage
{
    public function __construct(
        private readonly DeliveryRepository $deliveries,
        private readonly int $leaseSeconds,
    ) {}

    public function handle(DeliveryState $state): ?DeliveryReport
    {
        $state->attempt = $this->deliveries->beginAttempt(
            $state->tenant,
            $state->delivery->id,
            $state->delivery->lease,
            $this->leaseSeconds,
        );

        return $state->attempt === null ? $state->report(DeliveryResult::Skipped) : null;
    }
}
