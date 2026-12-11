<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryResult;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Contracts\CircuitBreaker;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;

/** Asks whether the endpoint should be sent anything right now. Waiting uses no attempt. */
final class CircuitGate implements Stage
{
    public function __construct(
        private readonly CircuitBreaker $circuit,
        private readonly DeliveryRepository $deliveries,
    ) {}

    public function handle(DeliveryState $state): ?DeliveryReport
    {
        $state->circuit = $this->circuit->acquire($state->tenant, $state->delivery->endpointId);

        if ($state->circuit->deferSeconds === null) {
            return null;
        }

        $deferred = $this->deliveries->release(
            $state->tenant,
            $state->delivery->id,
            $state->delivery->lease,
            $state->circuit->deferSeconds,
            $state->circuit->reason,
        );

        return $state->report($deferred ? DeliveryResult::Deferred : DeliveryResult::Skipped);
    }
}
