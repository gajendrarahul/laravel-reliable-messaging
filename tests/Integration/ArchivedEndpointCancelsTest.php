<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryCancelled;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ArchivedEndpointCancelsTest extends HttpDeliveryTestCase
{
    #[DataProvider('engines')]
    public function test_nothing_is_sent_to_an_archived_endpoint(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url(), ['archived_at' => '2026-01-01 00:00:00']);

        $row = $this->delivery($db, $id);
        self::assertSame(['cancelled', 'endpoint_archived'], [$row['status'], $row['last_failure_code']]);
        self::assertEquals(0, $row['attempt_count']);
        self::assertSame([], $this->attempts($db, $id));
        self::assertSame([], $receiver->requests());
        self::assertCount(1, $this->published(DeliveryCancelled::class));
    }
}
