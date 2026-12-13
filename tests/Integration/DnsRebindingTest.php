<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\Receiver;
use Gajendrarahul\ReliableMessaging\Tests\Support\SequencedDnsResolver;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * docs/security/ssrf-protection.md, "Verification (P7)": a name server that gives a
 * harmless answer to the check and another one to the connection must gain nothing.
 *
 * The real guard and the real transport are used. 127.0.0.2 stands for "an address
 * we are allowed to reach", and the receiver is listening on it. Nothing listens on
 * the "attacker's" answers, so a connection to one of them would fail.
 */
final class DnsRebindingTest extends HttpDeliveryTestCase
{
    /**
     * @return array{Connection, Receiver}
     */
    private function setUpRebinding(string $server, SequencedDnsResolver $dns): array
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver(address: '127.0.0.2');
        config()->set('reliable-messaging.security.allowed_ports', [443, $receiver->port]);
        config()->set('reliable-messaging.security.allowed_cidrs', ['127.0.0.2/32']);
        $this->application()->instance(DnsResolver::class, $dns);
        $this->application()->forgetInstance(DestinationGuard::class);

        return [$db, $receiver];
    }

    #[DataProvider('engines')]
    public function test_the_connection_goes_to_the_checked_address_after_one_lookup(string $server): void
    {
        $dns = new SequencedDnsResolver(['127.0.0.2'], ['127.0.0.3'], ['10.0.0.9']);
        [$db, $receiver] = $this->setUpRebinding($server, $dns);

        $id = $this->sendTo($db, $receiver->url());

        // Had the transport looked the name up again, it would have been sent to 127.0.0.3, where nothing listens.
        self::assertSame(['delivered', null, null], $this->outcome($db, $id));
        self::assertSame(1, $dns->calls);
        self::assertCount(1, $receiver->requests());
    }

    #[DataProvider('engines')]
    public function test_the_next_attempt_is_checked_again_and_blocked_when_the_name_now_points_inside(string $server): void
    {
        $dns = new SequencedDnsResolver(['127.0.0.2'], ['10.0.0.9']);
        [$db, $receiver] = $this->setUpRebinding($server, $dns);

        $id = $this->sendTo($db, $receiver->url('/status/503'));
        self::assertSame(['pending', 'transient', 'http_503'], $this->outcome($db, $id));

        $this->makeDue($db, $id);
        $this->deliver($this->claimOne());

        self::assertSame(['dead_lettered', 'security', 'ssrf_blocked_ip'], $this->outcome($db, $id));
        self::assertSame(2, $dns->calls);
        // Only the first attempt reached the receiver, and the second sent nothing anywhere.
        self::assertCount(1, $receiver->requests());
        $attempts = $this->attempts($db, $id);
        self::assertCount(2, $attempts);
        self::assertSame([null, null], [$attempts[1]['http_status'], $attempts[1]['response_excerpt']]);
    }

    #[DataProvider('engines')]
    public function test_one_public_answer_next_to_an_internal_one_is_blocked(string $server): void
    {
        $dns = new SequencedDnsResolver(['127.0.0.2', '10.0.0.9']);
        [$db, $receiver] = $this->setUpRebinding($server, $dns);

        $id = $this->sendTo($db, $receiver->url());

        self::assertSame(['dead_lettered', 'security', 'ssrf_blocked_ip'], $this->outcome($db, $id));
        self::assertSame([], $receiver->requests());
    }

    #[DataProvider('engines')]
    public function test_an_address_outside_the_allowed_range_is_not_reached_even_when_it_listens(string $server): void
    {
        $dns = new SequencedDnsResolver(['127.0.0.1']);
        [$db, $receiver] = $this->setUpRebinding($server, $dns);
        $listening = $this->receiver();
        config()->set('reliable-messaging.security.allowed_ports', [443, $receiver->port, $listening->port]);
        $this->application()->forgetInstance(DestinationGuard::class);

        $id = $this->sendTo($db, $listening->url());

        self::assertSame(['dead_lettered', 'security', 'ssrf_blocked_ip'], $this->outcome($db, $id));
        self::assertSame([], $listening->requests());
        self::assertSame([], $receiver->requests());
    }
}
