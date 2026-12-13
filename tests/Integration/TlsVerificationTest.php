<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\LoopbackGuard;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\TestCertificates;
use PHPUnit\Framework\Attributes\DataProvider;

/** Certificates are always checked. There is no setting that turns this off. */
final class TlsVerificationTest extends HttpDeliveryTestCase
{
    #[DataProvider('engines')]
    public function test_a_certificate_from_an_unknown_authority_is_refused(string $server): void
    {
        $db = $this->httpDatabase($server);
        // Only the system's authorities, which have never heard of the test one.
        $this->useHttpTransport(null);
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url());

        self::assertSame(['dead_lettered', 'security', 'tls_certificate_invalid'], $this->outcome($db, $id));
        self::assertSame([], $receiver->requests(), 'Nothing may be sent before the certificate is trusted.');
    }

    #[DataProvider('engines')]
    public function test_a_certificate_for_another_name_is_refused(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url('/hook', 'someone-else.test'));

        self::assertSame(['dead_lettered', 'security', 'tls_certificate_invalid'], $this->outcome($db, $id));
        self::assertSame([], $receiver->requests());
    }

    #[DataProvider('engines')]
    public function test_an_expired_certificate_is_refused(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver(TestCertificates::get()->expired);
        // It expired the second it was made.
        sleep(1);

        $id = $this->sendTo($db, $receiver->url());

        self::assertSame(['dead_lettered', 'security', 'tls_certificate_invalid'], $this->outcome($db, $id));
        self::assertSame([], $receiver->requests());
    }

    /** A handshake that fails for another reason may well work later. */
    #[DataProvider('engines')]
    public function test_a_server_that_does_not_speak_tls_is_a_transient_failure(string $server): void
    {
        $db = $this->httpDatabase($server);
        $plain = $this->plainReceiver();

        $id = $this->sendTo($db, 'https://receiver.test:'.$plain->port.'/');

        self::assertSame(['pending', 'transient', 'tls_handshake_failed'], $this->outcome($db, $id));
    }

    /** An address in the URL has to be named in the certificate too; the pin does not stand in for a name. */
    #[DataProvider('engines')]
    public function test_an_address_in_the_url_that_the_certificate_does_not_name_is_refused(string $server): void
    {
        $db = $this->httpDatabase($server);
        // The test certificate names receiver.test, 127.0.0.1 and ::1, and not this one.
        $this->application()->instance(DestinationGuard::class, new LoopbackGuard(['127.0.0.2']));
        $receiver = $this->receiver(address: '127.0.0.2');

        $id = $this->sendTo($db, $receiver->url('/hook', '127.0.0.2'));

        self::assertSame(['dead_lettered', 'security', 'tls_certificate_invalid'], $this->outcome($db, $id));
        self::assertSame([], $receiver->requests());
    }

    /** The refusal is permanent in effect: it is not retried, so a bad certificate is not sent to later either. */
    #[DataProvider('engines')]
    public function test_a_refused_certificate_is_a_security_failure_that_is_not_retried(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url('/hook', 'someone-else.test'));

        $delivery = $this->delivery($db, $id);
        self::assertSame('dead_lettered', $delivery['status']);
        self::assertCount(1, $this->attempts($db, $id));
    }
}
