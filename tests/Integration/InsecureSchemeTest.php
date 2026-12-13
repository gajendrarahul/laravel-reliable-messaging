<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SequencedDnsResolver;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Plain http needs two decisions: security.allow_insecure_http for the installation and
 * allow_insecure_http on the endpoint. Either one alone is refused, with the real guard.
 */
final class InsecureSchemeTest extends HttpDeliveryTestCase
{
    /**
     * @return array<string, array{string, bool, bool, bool}>
     */
    public static function flags(): array
    {
        $cases = [];

        foreach (TestServers::cases() as [$server]) {
            foreach ([
                'neither' => [false, false, false],
                'the installation only' => [true, false, false],
                'the endpoint only' => [false, true, false],
                'both' => [true, true, true],
            ] as $name => [$global, $endpoint, $sent]) {
                $cases[($server === '' ? 'no server' : $server).": {$name}"] = [$server, $global, $endpoint, $sent];
            }
        }

        return $cases;
    }

    #[DataProvider('flags')]
    public function test_plain_http_is_sent_only_when_both_say_so(string $server, bool $global, bool $endpoint, bool $sent): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->plainReceiver();
        config()->set('reliable-messaging.security.allow_insecure_http', $global);
        config()->set('reliable-messaging.security.allowed_cidrs', ['127.0.0.1/32']);
        config()->set('reliable-messaging.security.allowed_ports', [443, $receiver->port]);
        $this->application()->instance(DnsResolver::class, new SequencedDnsResolver(['127.0.0.1']));
        $this->application()->forgetInstance(DestinationGuard::class);

        $id = $this->sendTo($db, $receiver->url(), ['allow_insecure_http' => $endpoint]);

        if ($sent) {
            self::assertSame(['delivered', null, null], $this->outcome($db, $id));
            self::assertCount(1, $receiver->requests());
        } else {
            self::assertSame(['dead_lettered', 'configuration', 'insecure_scheme'], $this->outcome($db, $id));
            self::assertSame([], $receiver->requests());
        }
    }

    #[DataProvider('engines')]
    public function test_the_flags_do_not_open_an_internal_address(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->plainReceiver();
        config()->set('reliable-messaging.security.allow_insecure_http', true);
        config()->set('reliable-messaging.security.allowed_ports', [443, $receiver->port]);
        $this->application()->instance(DnsResolver::class, new SequencedDnsResolver(['127.0.0.1']));
        $this->application()->forgetInstance(DestinationGuard::class);

        $id = $this->sendTo($db, $receiver->url(), ['allow_insecure_http' => true]);

        self::assertSame(['dead_lettered', 'security', 'ssrf_blocked_ip'], $this->outcome($db, $id));
        self::assertSame([], $receiver->requests());
    }
}
