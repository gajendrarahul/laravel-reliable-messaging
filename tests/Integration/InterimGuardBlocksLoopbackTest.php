<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** With the guard that ships, nothing on this machine or its network is reachable. */
final class InterimGuardBlocksLoopbackTest extends HttpDeliveryTestCase
{
    #[DataProvider('engines')]
    public function test_a_receiver_on_this_machine_is_never_contacted(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        config()->set('reliable-messaging.security.allowed_ports', [443, $receiver->port]);
        $this->application()->forgetInstance(DestinationGuard::class);
        // A public-looking name that resolves to this machine.
        $this->dns->answer('receiver.test', '127.0.0.1');
        // One public address does not make up for a private one.
        $this->dns->answer('mixed.test', '93.184.216.34', '127.0.0.1');

        $urls = [
            $receiver->url(),
            $receiver->url('/hook', 'mixed.test'),
            $receiver->url('/hook', '127.0.0.1'),
            $receiver->url('/hook', '[::1]'),
            $receiver->url('/hook', '[::ffff:127.0.0.1]'),
        ];

        foreach ($urls as $url) {
            $id = $this->sendTo($db, $url);

            self::assertSame(['dead_lettered', 'security', 'ssrf_blocked_ip'], $this->outcome($db, $id), $url);
        }

        self::assertSame([], $receiver->requests());
    }
}
