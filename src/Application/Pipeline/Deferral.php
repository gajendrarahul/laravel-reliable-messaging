<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline;

use Gajendrarahul\ReliableMessaging\Application\SettlementEvents;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeferred;
use Psr\Log\LoggerInterface;

/**
 * Puts a delivery off without using an attempt, or gives up on it when it has
 * been put off for too long (OD-04).
 */
final class Deferral
{
    public const EXPIRED = 'deferral_expired';

    public function __construct(
        private readonly TransactionRunner $transactions,
        private readonly DeliveryRepository $deliveries,
        private readonly MessageRepository $messages,
        private readonly Clock $clock,
        private readonly EventPublisher $events,
        private readonly LoggerInterface $logger,
        private readonly int $maxSeconds,
    ) {}

    public function defer(DeliveryState $state, int $seconds, DeferReason $reason): DeliveryReport
    {
        $delivery = $state->delivery;
        // While a probe is out nobody knows whether the endpoint is back. Giving up then would kill
        // the backlog of a healthy endpoint when workers return after a long stop.
        $limit = $reason === DeferReason::ProbeInProgress ? null : $this->maxSeconds;

        if ($this->deliveries->release($state->tenant, $delivery->id, $delivery->lease, $seconds, $reason, $limit)) {
            $this->announce($state, $seconds, $reason);

            return $state->report(DeliveryResult::Deferred);
        }

        // Refused: put off for too long, or the lease is gone. Only the first can be expired.
        return $state->report($limit !== null && $this->expire($state, $limit, $reason) ? DeliveryResult::Dead : DeliveryResult::Skipped);
    }

    private function announce(DeliveryState $state, int $seconds, DeferReason $reason): void
    {
        $delivery = $state->delivery;
        $this->logger->debug('messaging.delivery.deferred', [
            'tenant_id' => $state->tenant->tenantId,
            'delivery_id' => $delivery->id->value,
            'endpoint_id' => $delivery->endpointId->value,
            'reason' => $reason->value,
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
            $reason->value,
            $now->modify("+{$seconds} seconds"),
        ));
    }

    /** No attempt was made, so none is recorded, and the circuit learns nothing. */
    private function expire(DeliveryState $state, int $limit, DeferReason $reason): bool
    {
        $delivery = $state->delivery;
        $expired = $this->transactions->run($state->tenant, function (EventBuffer $events) use ($state, $delivery, $limit): bool {
            if (! $this->deliveries->expireDeferred($state->tenant, $delivery->id, $delivery->lease, $limit, FailureClass::Permanent, self::EXPIRED)) {
                return false;
            }

            $settlement = $this->messages->settle($state->tenant, $delivery->messageId);
            $now = $this->clock->now();
            $events->raise(new DeliveryDeadLettered(
                $state->tenant->tenantId,
                $state->message?->correlationId,
                $now,
                $state->workerId,
                $delivery->messageId->value,
                $delivery->id->value,
                $delivery->endpointId->value,
                self::EXPIRED,
                $delivery->attemptCount,
                FailureClass::Permanent->value,
            ));
            SettlementEvents::raise($events, $state->tenant->tenantId, $delivery->messageId, $settlement, $now, $state->workerId);

            return true;
        });

        if ($expired) {
            $this->logger->warning('messaging.delivery.dead_lettered', [
                'tenant_id' => $state->tenant->tenantId,
                'message_id' => $delivery->messageId->value,
                'delivery_id' => $delivery->id->value,
                'endpoint_id' => $delivery->endpointId->value,
                'attempt' => $delivery->attemptCount,
                'worker_id' => $state->workerId,
                'failure_class' => FailureClass::Permanent->value,
                'failure_code' => self::EXPIRED,
                'reason' => $reason->value,
            ]);
        }

        return $expired;
    }
}
