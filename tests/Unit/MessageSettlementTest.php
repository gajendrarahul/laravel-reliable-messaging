<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryStatus as D;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageSettlement;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus as M;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessageSettlementTest extends TestCase
{
    /**
     * @return array<string, array{list<D>, M}>
     */
    public static function cases(): array
    {
        return [
            'all delivered' => [[D::Delivered], M::Completed],
            'delivered and cancelled' => [[D::Delivered, D::Cancelled], M::Completed],
            'all cancelled' => [[D::Cancelled], M::Completed],
            'one still pending' => [[D::Delivered, D::DeadLettered, D::Pending], M::Pending],
            'one being sent' => [[D::Delivered, D::InFlight], M::Pending],
            'one dead, rest finished' => [[D::Delivered, D::Cancelled, D::DeadLettered], M::DeadLettered],
        ];
    }

    /**
     * @param  list<D>  $deliveries
     */
    #[DataProvider('cases')]
    public function test_the_message_status_follows_its_deliveries(array $deliveries, M $expected): void
    {
        self::assertSame($expected, MessageSettlement::statusFor($deliveries));
    }
}
