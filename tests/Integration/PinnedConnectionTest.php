<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\LoopbackGuard;
use PHPUnit\Framework\Attributes\DataProvider;

/** The connection goes to the address that was checked, never to one looked up again. */
final class PinnedConnectionTest extends HttpDeliveryTestCase
{
    /** "receiver.test" exists in no DNS, so arriving at all proves the pin was used. */
    #[DataProvider('engines')]
    public function test_the_pinned_address_is_the_one_connected_to(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url());

        self::assertSame(['delivered', null, null], $this->outcome($db, $id));
        self::assertCount(1, $receiver->requests());
    }

    #[DataProvider('engines')]
    public function test_an_ipv6_address_can_be_pinned(string $server): void
    {
        $db = $this->httpDatabase($server);

        if (@stream_socket_server('tcp://[::1]:0') === false) {
            self::markTestSkipped('This machine has no IPv6 loopback.');
        }

        $this->application()->instance(DestinationGuard::class, new LoopbackGuard(['::1']));
        $receiver = $this->receiver(address: '::1');

        $id = $this->sendTo($db, $receiver->url());

        self::assertSame(['delivered', null, null], $this->outcome($db, $id));
        self::assertCount(1, $receiver->requests());
    }

    /** An address written in the URL is not looked up, so it can disagree with the pin. */
    #[DataProvider('engines')]
    public function test_a_connection_to_any_other_address_is_a_security_failure(string $server): void
    {
        $db = $this->httpDatabase($server);
        $this->application()->instance(DestinationGuard::class, new LoopbackGuard(['127.0.0.2']));
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url('/hook', '127.0.0.1'));

        self::assertSame(['dead_lettered', 'security', 'ssrf_pin_mismatch'], $this->outcome($db, $id));
        $attempt = $this->attempts($db, $id)[0];
        self::assertSame([null, null], [$attempt['http_status'], $attempt['response_excerpt']], 'The answer is thrown away.');
    }

    /**
     * A proxy in the environment would choose the address itself. Some application servers put a request's
     * "Proxy" header into $_SERVER['HTTP_PROXY'], which Guzzle before 7.19.1 and 8.8.1 reads
     * (GHSA-jxpx-53gf-mvvw).
     */
    #[DataProvider('engines')]
    public function test_proxy_variables_in_the_environment_are_ignored(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        $names = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'];
        $before = [];
        $serverBefore = $_SERVER;

        foreach ($names as $name) {
            $before[$name] = getenv($name);
        }

        try {
            foreach ($names as $name) {
                // Nothing listens there.
                putenv("{$name}=http://127.0.0.1:1");
                $_SERVER[$name] = 'http://127.0.0.1:1';
            }

            $id = $this->sendTo($db, $receiver->url());
        } finally {
            $_SERVER = $serverBefore;

            foreach ($before as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }

        self::assertSame(['delivered', null, null], $this->outcome($db, $id));
    }
}
