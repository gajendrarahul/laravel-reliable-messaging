<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DisabledEndpointDefersTest extends HttpDeliveryTestCase
{
    #[DataProvider('engines')]
    public function test_a_disabled_endpoint_waits_without_using_an_attempt(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url(), ['enabled' => false]);

        $row = $this->delivery($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertEquals([0, 1], [$row['attempt_count'], $row['deferral_count']]);
        self::assertSame(300.0, round($this->seconds($row['available_at']) - $this->seconds($row['updated_at'])));
        self::assertSame([], $this->attempts($db, $id));
        self::assertSame([], $receiver->requests());

        // Enabled again, it goes out as the first attempt.
        $db->table('webhook_endpoints')->update(['enabled' => true]);
        $this->makeDue($db, $id);
        $this->deliver($this->claimOne());

        self::assertSame('delivered', $this->delivery($db, $id)['status']);
        self::assertSame('1', $receiver->requests()[0]->header('webhook-attempt'));
    }
}
