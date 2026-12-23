<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportRequest;
use Gajendrarahul\ReliableMessaging\Infrastructure\Http\HttpTransportDriver;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\Receiver;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\TestCertificates;
use PHPUnit\Framework\Attributes\DataProvider;

final class ResponseLimitTest extends HttpDeliveryTestCase
{
    /** The status decides, however much follows it. */
    #[DataProvider('engines')]
    public function test_an_oversized_body_does_not_change_the_outcome(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $accepted = $this->sendTo($db, $receiver->url('/huge?bytes=5000000'));
        $failed = $this->sendTo($db, $receiver->url('/huge?bytes=5000000&status=500'));

        self::assertSame(['delivered', null, null], $this->outcome($db, $accepted));
        self::assertSame(['pending', 'transient', 'http_500'], $this->outcome($db, $failed));
        $excerpt = $this->text($this->attempts($db, $accepted)[0]['response_excerpt']);
        self::assertLessThanOrEqual(2048, strlen($excerpt));
        self::assertStringStartsWith('aaaa', $excerpt);
    }

    #[DataProvider('engines')]
    public function test_an_endless_body_is_cut_off_without_using_memory(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        $id = $this->sendTo($db, $receiver->url('/endless'));

        self::assertSame(['delivered', null, null], $this->outcome($db, $id));
        self::assertLessThan(5_000_000, memory_get_peak_usage() - $before);
        self::assertLessThan(5000, (int) $this->text($this->attempts($db, $id)[0]['duration_ms']));
    }

    /** The request asks for no compression; a hostile receiver compresses anyway. */
    public function test_a_compressed_body_is_never_unpacked(): void
    {
        $receiver = $this->receiver();
        $transport = new HttpTransportDriver(caBundle: TestCertificates::get()->authority);

        $result = $transport->send(new TransportRequest(
            $receiver->url('/gzip?bytes=20000000'), ['127.0.0.1'], $receiver->port, [], '{}', 5, 5, maxResponseBytes: 100_000, excerptBytes: 100_000,
        ));

        // Unpacked it would be 20 MB: over the limit, and all "a".
        self::assertSame([200, false], [$result->httpStatus, $result->responseTruncated]);
        self::assertStringStartsWith("\x1f", (string) $result->responseExcerpt, 'the packed bytes, made readable');
        self::assertStringNotContainsString('aaaa', (string) $result->responseExcerpt);
    }

    #[DataProvider('engines')]
    public function test_a_compressed_body_does_not_change_the_outcome(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        $id = $this->sendTo($db, $receiver->url('/gzip?bytes=20000000'));

        self::assertSame(['delivered', null, null], $this->outcome($db, $id));
        self::assertLessThan(5_000_000, memory_get_peak_usage() - $before);
    }

    public function test_the_transport_says_when_it_stopped_reading(): void
    {
        $receiver = $this->receiver();
        $transport = new HttpTransportDriver(caBundle: TestCertificates::get()->authority);
        $send = static fn (string $path) => $transport->send(new TransportRequest(
            $receiver->url($path), ['127.0.0.1'], $receiver->port, [], '{}', 5, 5, maxResponseBytes: 1000, excerptBytes: 10,
        ));

        $over = $send('/huge?bytes=1001');
        $exact = $send('/huge?bytes=1000');

        self::assertSame([200, true, str_repeat('a', 10)], [$over->httpStatus, $over->responseTruncated, $over->responseExcerpt]);
        self::assertSame([200, false], [$exact->httpStatus, $exact->responseTruncated]);
        self::assertSame(Receiver::HOST.':'.$receiver->port, $receiver->requests()[0]->header('host'));
    }

    /** Guzzle 7 and 8 report a failure differently. Both must give curl's words, without the URL. */
    public function test_the_error_detail_is_what_curl_said_and_never_the_url(): void
    {
        $free = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($free);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($free, false), ':'), 1);
        fclose($free);

        $result = (new HttpTransportDriver)->send(new TransportRequest(
            'https://127.0.0.1:'.$port.'/hook?token=do-not-store', ['127.0.0.1'], $port, [], '{}', 5, 5, maxResponseBytes: 1000, excerptBytes: 10,
        ));

        self::assertSame(FailureCode::ConnectionRefused, $result->failureCode);
        self::assertStringContainsStringIgnoringCase('connect', (string) $result->errorDetail);
        self::assertStringNotContainsString('do-not-store', (string) $result->errorDetail);
    }

    /** A receiver can put anything in a response, including what we sent it. */
    #[DataProvider('engines')]
    public function test_a_secret_or_signature_echoed_back_is_not_stored(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();
        $bare = substr(self::SECRET, strlen('whsec_'));

        $id = $this->sendTo($db, $receiver->url('/echo?text='.rawurlencode(self::SECRET.' '.$bare."\n\0line")));

        $signature = substr($receiver->requests()[0]->header('webhook-signature'), 3);
        $stored = $this->text($this->attempts($db, $id)[0]['response_excerpt']);
        self::assertStringNotContainsString($bare, $stored);
        self::assertStringNotContainsString($signature, $stored);
        self::assertStringContainsString('[redacted:secret]', $stored);
        self::assertStringContainsString('[redacted:signature]', $stored);
        self::assertDoesNotMatchRegularExpression('/[\x00-\x1f]/', $stored);
    }

    #[DataProvider('engines')]
    public function test_bytes_that_are_not_text_can_still_be_stored(string $server): void
    {
        $db = $this->httpDatabase($server);

        $id = $this->sendTo($db, $this->receiver()->url('/status/500?body=%FF%FE%00%C3%28ok'));

        self::assertSame(['pending', 'transient', 'http_500'], $this->outcome($db, $id));
        self::assertStringContainsString('ok', $this->text($this->attempts($db, $id)[0]['response_excerpt']));
    }

    #[DataProvider('engines')]
    public function test_retry_after_is_recorded(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $asked = $this->sendTo($db, $receiver->url('/status/429?retry_after=120'));
        // A permanent failure is not retried, so the header means nothing.
        $ignored = $this->sendTo($db, $receiver->url('/status/404?retry_after=120'));

        self::assertEquals(120, $this->attempts($db, $asked)[0]['retry_after_seconds']);
        self::assertNull($this->attempts($db, $ignored)[0]['retry_after_seconds']);
    }
}
