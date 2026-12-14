<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliverySucceeded;

/**
 * Counts each event as a metric, then publishes it. When
 * `observability.events.delivery_succeeded` is off, DeliverySucceeded is still
 * counted but not dispatched, so a high-volume host pays for no listener calls.
 */
final class MeteredEventPublisher implements EventPublisher
{
    public function __construct(
        private readonly EventPublisher $inner,
        private readonly EventMetrics $metrics,
        private readonly bool $publishDeliverySucceeded,
    ) {}

    public function publish(object $event): void
    {
        try {
            $this->metrics->handle($event);
        } catch (\Throwable) {
            // A metric must never stop an event.
        }

        if ($event instanceof DeliverySucceeded && ! $this->publishDeliverySucceeded) {
            return;
        }

        $this->inner->publish($event);
    }
}
