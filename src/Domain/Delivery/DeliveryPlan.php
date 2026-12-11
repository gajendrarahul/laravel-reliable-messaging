<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;

/**
 * The deliveries for one message: one per subscribed endpoint, ordered by
 * endpoint id so the same endpoints always give the same plan (ADR-021).
 */
final readonly class DeliveryPlan
{
    /** @var list<PlannedDelivery> */
    public array $deliveries;

    public function __construct(PlannedDelivery ...$deliveries)
    {
        $byEndpoint = [];

        foreach ($deliveries as $delivery) {
            if (isset($byEndpoint[$delivery->endpointId->value])) {
                throw new \InvalidArgumentException('A plan has one delivery per endpoint.');
            }

            $byEndpoint[$delivery->endpointId->value] = $delivery;
        }

        ksort($byEndpoint, SORT_STRING);
        $this->deliveries = array_values($byEndpoint);
    }

    /**
     * Disabled endpoints are included: their deliveries wait until they are enabled.
     *
     * @param  list<Subscription>  $subscriptions  endpoints that are not archived
     * @param  \Closure(): DeliveryId  $newId
     */
    public static function for(EventType $type, array $subscriptions, int $defaultMaxAttempts, \Closure $newId): self
    {
        $matcher = new SubscriptionMatcher;
        $matched = array_filter(
            $subscriptions,
            static fn (Subscription $subscription): bool => $matcher->matches($subscription->eventTypes, $type),
        );
        usort($matched, static fn (Subscription $a, Subscription $b): int => strcmp($a->endpointId->value, $b->endpointId->value));

        return new self(...array_map(
            static fn (Subscription $subscription): PlannedDelivery => new PlannedDelivery(
                $newId(),
                $subscription->endpointId,
                $subscription->maxAttempts ?? $defaultMaxAttempts,
                $subscription->configVersion,
            ),
            $matched,
        ));
    }

    public function count(): int
    {
        return count($this->deliveries);
    }
}
