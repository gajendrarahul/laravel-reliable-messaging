<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\Receiver;
use PHPUnit\Framework\Attributes\DataProvider;

/** The request specification of docs/api/transport-contracts.md, read off the wire. */
final class HeadersTest extends HttpDeliveryTestCase
{
    #[DataProvider('engines')]
    public function test_the_request_carries_exactly_the_documented_headers(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        $before = time();

        $id = $this->sendTo($db, $receiver->url());

        $request = $receiver->requests()[0];
        $headers = array_keys($request->headers);
        sort($headers);
        self::assertSame([
            'accept-encoding', 'content-length', 'content-type', 'host', 'user-agent', 'webhook-attempt',
            'webhook-delivery-id', 'webhook-event-type', 'webhook-id', 'webhook-signature', 'webhook-timestamp',
        ], array_values(array_diff($headers, ['accept'])));
        self::assertSame(Receiver::HOST.':'.$receiver->port, $request->header('host'));
        self::assertSame('application/json', $request->header('content-type'));
        self::assertSame('identity', $request->header('accept-encoding'));
        self::assertSame('LaravelReliableMessaging/1.x', $request->header('user-agent'));
        self::assertSame((string) strlen($request->body), $request->header('content-length'));
        self::assertSame($id, $request->header('webhook-delivery-id'));
        self::assertSame('1', $request->header('webhook-attempt'));
        self::assertSame('order.placed', $request->header('webhook-event-type'));
        self::assertGreaterThanOrEqual($before, (int) $request->header('webhook-timestamp'));
        self::assertLessThanOrEqual(time(), (int) $request->header('webhook-timestamp'));
        self::assertMatchesRegularExpression('/\Av1,[A-Za-z0-9+\/]{43}=\z/', $request->header('webhook-signature'));
    }

    #[DataProvider('engines')]
    public function test_the_user_agent_can_be_changed(string $server): void
    {
        config()->set('reliable-messaging.http.user_agent', 'Shop/2.0 (webhooks)');
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $this->sendTo($db, $receiver->url());

        self::assertSame('Shop/2.0 (webhooks)', $receiver->requests()[0]->header('user-agent'));
    }
}
