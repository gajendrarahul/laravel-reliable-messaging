<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryResult;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryState;
use Gajendrarahul\ReliableMessaging\Application\SettlementEvents;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryCancelled;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeferred;
use Psr\Log\LoggerInterface;

/**
 * The endpoint may have changed since the message was recorded. An archived one
 * gets nothing; a disabled one gets it later. Neither uses an attempt.
 */
final class EndpointGate implements Stage
{
    private const ARCHIVED = 'endpoint_archived';

    public function __construct(
        private readonly TransactionRunner $transactions,
        private readonly DeliveryRepository $deliveries,
        private readonly MessageRepository $messages,
        private readonly Clock $clock,
        private readonly EventPublisher $events,
        private readonly LoggerInterface $logger,
        private readonly int $disabledDeferSeconds,
    ) {}

    public function handle(DeliveryState $state): ?DeliveryReport
    {
        $endpoint = $state->endpoint();

        if ($endpoint->archivedAt !== null) {
            return $state->report($this->cancel($state) ? DeliveryResult::Cancelled : DeliveryResult::Skipped);
        }

        if (! $endpoint->enabled) {
            $deferred = $this->deliveries->release(
                $state->tenant,
                $state->delivery->id,
                $state->delivery->lease,
                $this->disabledDeferSeconds,
                DeferReason::EndpointDisabled,
            );

            if ($deferred) {
                $this->logger->debug('messaging.delivery.deferred', [
                    'tenant_id' => $state->tenant->tenantId,
                    'delivery_id' => $state->delivery->id->value,
                    'endpoint_id' => $state->delivery->endpointId->value,
                    'reason' => DeferReason::EndpointDisabled->value,
                ]);
                $now = $this->clock->now();
                $this->events->publish(new DeliveryDeferred(
                    $state->tenant->tenantId,
                    $now,
                    $state->workerId,
                    $state->delivery->messageId->value,
                    $state->delivery->id->value,
                    $state->delivery->endpointId->value,
                    DeferReason::EndpointDisabled->value,
                    $now->modify("+{$this->disabledDeferSeconds} seconds"),
                ));
            }

            return $state->report($deferred ? DeliveryResult::Deferred : DeliveryResult::Skipped);
        }

        return null;
    }

    /** Covers a delivery planned while the endpoint was being archived. */
    private function cancel(DeliveryState $state): bool
    {
        $delivery = $state->delivery;

        return $this->transactions->run($state->tenant, function (EventBuffer $events) use ($state, $delivery): bool {
            if (! $this->deliveries->cancelLeased($state->tenant, $delivery->id, $delivery->lease, self::ARCHIVED)) {
                return false;
            }

            $events->raise(new DeliveryCancelled(
                $state->tenant->tenantId,
                $this->clock->now(),
                $delivery->messageId->value,
                $delivery->id->value,
                $delivery->endpointId->value,
                self::ARCHIVED,
                $state->workerId,
                $state->workerId,
            ));
            SettlementEvents::raise(
                $events,
                $state->tenant->tenantId,
                $delivery->messageId,
                $this->messages->settle($state->tenant, $delivery->messageId),
                $this->clock->now(),
                $state->workerId,
            );

            return true;
        });
    }
}
