<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryResult;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Contracts\CircuitBreaker;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\RandomSource;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitHalfOpened;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeferred;
use Psr\Log\LoggerInterface;

/** Asks whether the endpoint should be sent anything right now. Waiting uses no attempt. */
final class CircuitGate implements Stage
{
    /**
     * Deliveries put off until the same moment would all wake together. A few
     * seconds of spread lets most of them find the probe taken and wait again.
     */
    public const JITTER_SECONDS = 5;

    public function __construct(
        private readonly CircuitBreaker $circuit,
        private readonly DeliveryRepository $deliveries,
        private readonly RandomSource $random,
        private readonly Clock $clock,
        private readonly EventPublisher $events,
        private readonly LoggerInterface $logger,
    ) {}

    public function handle(DeliveryState $state): ?DeliveryReport
    {
        $decision = $state->circuit = $this->circuit->acquire($state->tenant, $state->delivery->endpointId);
        $delivery = $state->delivery;

        if ($decision->probeToken !== null) {
            $this->events->publish(new CircuitHalfOpened(
                $state->tenant->tenantId,
                $this->clock->now(),
                $state->workerId,
                $delivery->endpointId->value,
            ));
        }

        if ($decision->deferSeconds === null || $decision->reason === null) {
            return null;
        }

        $seconds = $decision->deferSeconds + $this->random->integer(0, self::JITTER_SECONDS);
        $deferred = $this->deliveries->release($state->tenant, $delivery->id, $delivery->lease, $seconds, $decision->reason);

        if ($deferred) {
            $this->logger->debug('messaging.delivery.deferred', [
                'tenant_id' => $state->tenant->tenantId,
                'delivery_id' => $delivery->id->value,
                'endpoint_id' => $delivery->endpointId->value,
                'reason' => $decision->reason->value,
                'defer_seconds' => $seconds,
            ]);
            $now = $this->clock->now();
            $this->events->publish(new DeliveryDeferred(
                $state->tenant->tenantId,
                $now,
                $state->workerId,
                $delivery->messageId->value,
                $delivery->id->value,
                $delivery->endpointId->value,
                $decision->reason->value,
                $now->modify("+{$seconds} seconds"),
            ));
        }

        return $state->report($deferred ? DeliveryResult::Deferred : DeliveryResult::Skipped);
    }
}
