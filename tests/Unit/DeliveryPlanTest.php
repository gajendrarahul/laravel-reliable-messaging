<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryPlan;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\PlannedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\Subscription;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;
use PHPUnit\Framework\TestCase;

final class DeliveryPlanTest extends TestCase
{
    public function test_it_plans_one_delivery_per_matching_endpoint_in_endpoint_order(): void
    {
        $subscriptions = [
            $this->subscription(3, ['*'], null, 7),
            $this->subscription(1, ['order.*', 'order.placed'], 4, 2),
            $this->subscription(2, ['invoice.paid'], null, 1),
        ];

        $plan = $this->plan($subscriptions);

        self::assertSame(2, $plan->count());
        self::assertSame(
            [[$this->endpoint(1)->value, 4, 2], [$this->endpoint(3)->value, 12, 7]],
            array_map(static fn (PlannedDelivery $d): array => [$d->endpointId->value, $d->maxAttempts, $d->endpointConfigVersion], $plan->deliveries),
        );
    }

    public function test_the_input_order_does_not_change_the_plan(): void
    {
        $subscriptions = [$this->subscription(2, ['*']), $this->subscription(1, ['*'])];

        self::assertEquals($this->plan($subscriptions), $this->plan(array_reverse($subscriptions)));
    }

    public function test_no_match_gives_an_empty_plan(): void
    {
        self::assertSame(0, $this->plan([$this->subscription(1, ['invoice.*'])])->count());
        self::assertSame(0, (new DeliveryPlan)->count());
    }

    public function test_an_endpoint_cannot_appear_twice(): void
    {
        $delivery = new PlannedDelivery(new DeliveryId($this->uuid(9)), $this->endpoint(1), 1, 1);

        $this->expectException(\InvalidArgumentException::class);

        new DeliveryPlan($delivery, $delivery);
    }

    /**
     * @param  list<Subscription>  $subscriptions
     */
    private function plan(array $subscriptions): DeliveryPlan
    {
        $next = 0;

        return DeliveryPlan::for(new EventType('order.placed'), $subscriptions, 12, function () use (&$next): DeliveryId {
            return new DeliveryId($this->uuid(++$next));
        });
    }

    /**
     * @param  list<string>  $patterns
     */
    private function subscription(int $endpoint, array $patterns, ?int $maxAttempts = null, int $version = 1): Subscription
    {
        return new Subscription($this->endpoint($endpoint), $patterns, $maxAttempts, $version);
    }

    private function endpoint(int $number): EndpointId
    {
        return new EndpointId($this->uuid($number));
    }

    private function uuid(int $number): string
    {
        return sprintf('00000000-0000-7000-8000-%012d', $number);
    }
}
