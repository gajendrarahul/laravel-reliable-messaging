<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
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
}
