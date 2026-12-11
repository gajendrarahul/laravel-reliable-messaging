<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\Receiver;
use PHPUnit\Framework\Attributes\DataProvider;

final class TimeoutTest extends HttpDeliveryTestCase
{
    #[DataProvider('engines')]
    public function test_a_connection_that_never_completes_ends_at_the_connect_timeout(string $server): void
    {
        $db = $this->httpDatabase($server);
        // Accepts TCP connections and never answers the TLS handshake.
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($silent);
        $name = (string) stream_socket_get_name($silent, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $id = $this->sendTo($db, 'https://'.Receiver::HOST.":{$port}/", ['connect_timeout_seconds' => 1, 'timeout_seconds' => 20]);
        fclose($silent);

        self::assertSame(['pending', 'transient', 'connect_timeout'], $this->outcome($db, $id));
        $this->assertTookAboutOneSecond($this->attempts($db, $id)[0]['duration_ms']);
    }

    #[DataProvider('engines')]
    public function test_a_slow_answer_ends_at_the_total_timeout(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url('/slow?seconds=8'), ['timeout_seconds' => 1]);

        self::assertSame(['pending', 'transient', 'request_timeout'], $this->outcome($db, $id));
        $this->assertTookAboutOneSecond($this->attempts($db, $id)[0]['duration_ms']);
    }

    /** A 200 whose body never finishes is not a delivery. */
    #[DataProvider('engines')]
    public function test_a_body_that_stalls_ends_at_the_total_timeout(string $server): void
    {
        $db = $this->httpDatabase($server);

        $id = $this->sendTo($db, $this->receiver()->url('/slow-body?seconds=8'), ['timeout_seconds' => 1]);

        self::assertSame(['pending', 'transient', 'request_timeout'], $this->outcome($db, $id));
    }

    #[DataProvider('engines')]
    public function test_nothing_listening_is_a_refused_connection(string $server): void
    {
        $db = $this->httpDatabase($server);
        $closed = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($closed);
        $name = (string) stream_socket_get_name($closed, false);
        fclose($closed);

        $id = $this->sendTo($db, 'https://'.Receiver::HOST.':'.substr($name, (int) strrpos($name, ':') + 1).'/');

        self::assertSame(['pending', 'transient', 'connection_refused'], $this->outcome($db, $id));
        $message = $this->text($this->attempts($db, $id)[0]['error_message']);
        self::assertStringContainsString('connect', strtolower($message));
    }

    private function assertTookAboutOneSecond(mixed $milliseconds): void
    {
        $milliseconds = (int) $this->text($milliseconds);
        self::assertGreaterThanOrEqual(900, $milliseconds);
        self::assertLessThan(5000, $milliseconds);
    }
}
