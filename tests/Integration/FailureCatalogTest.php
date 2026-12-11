<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every outbound failure code a receiver can cause, produced by a real receiver.
 * Codes that come from the network or from configuration have tests of their own:
 * timeouts, TLS, pinning, the destination guard and unreadable secrets.
 */
final class FailureCatalogTest extends HttpDeliveryTestCase
{
    /**
     * @return array<string, array{string, string, string, string}> engine, path, class, code
     */
    public static function answers(): array
    {
        $answers = [];

        foreach ([408, 425, 429, 500, 502, 503, 504] as $status) {
            $answers[(string) $status] = ["/status/{$status}", 'transient', "http_{$status}"];
        }

        foreach ([400, 404, 405, 409, 410, 413, 415, 422] as $status) {
            $answers[(string) $status] = ["/status/{$status}", 'permanent', "http_{$status}"];
        }

        $answers += [
            '501' => ['/status/501', 'transient', 'http_5xx_other'],
            '599' => ['/status/599', 'transient', 'http_5xx_other'],
            '402' => ['/status/402', 'permanent', 'http_4xx_other'],
            '451' => ['/status/451', 'permanent', 'http_4xx_other'],
            '401' => ['/status/401', 'security', 'http_401'],
            '403' => ['/status/403', 'security', 'http_403'],
            'redirect' => ['/redirect', 'configuration', 'redirect_not_followed'],
            'informational final status' => ['/switch-protocols', 'transient', 'http_1xx_unexpected'],
            'closed without answering' => ['/close', 'transient', 'connection_reset'],
            'connection reset' => ['/reset', 'transient', 'connection_reset'],
            'answer cut off' => ['/partial', 'transient', 'connection_reset'],
            'not HTTP at all' => ['/garbage', 'transient', 'connection_reset'],
        ];

        $cases = [];

        foreach (TestServers::cases() as $engine => [$server]) {
            foreach ($answers as $name => [$path, $class, $code]) {
                $cases["{$name} @{$engine}"] = [$server, $path, $class, $code];
            }
        }

        return $cases;
    }

    #[DataProvider('answers')]
    public function test_the_answer_is_classified(string $server, string $path, string $class, string $code): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url($path));

        // Only transient failures are tried again.
        self::assertSame([$class === 'transient' ? 'pending' : 'dead_lettered', $class, $code], $this->outcome($db, $id));
        $attempt = $this->attempts($db, $id)[0];
        self::assertSame(["{$class}_failure", $class, $code], [$attempt['outcome'], $attempt['failure_class'], $attempt['failure_code']]);
        self::assertCount(1, $receiver->requests());
    }

    /**
     * The real guard, with names it can resolve any way the test needs.
     *
     * @return array<string, array{string, string, list<string>|null, string, string}> engine, URL, DNS answer, class, code
     */
    public static function refusals(): array
    {
        $refusals = [
            'a private address' => ['https://internal.test/', ['10.0.0.5'], 'security', 'ssrf_blocked_ip'],
            'a port that is not allowed' => ['https://public.test:8443/', ['93.184.216.34'], 'security', 'ssrf_blocked_port'],
            'plain http' => ['http://public.test/', ['93.184.216.34'], 'configuration', 'insecure_scheme'],
            'credentials in the URL' => ['https://user:password@public.test/', ['93.184.216.34'], 'configuration', 'invalid_url'],
            'a name that does not exist' => ['https://missing.test/', [], 'transient', 'dns_nxdomain'],
            'a name server that does not answer' => ['https://silent.test/', null, 'transient', 'dns_temporary_failure'],
        ];

        $cases = [];

        foreach (TestServers::cases() as $engine => [$server]) {
            foreach ($refusals as $name => [$url, $answer, $class, $code]) {
                $cases["{$name} @{$engine}"] = [$server, $url, $answer, $class, $code];
            }
        }

        return $cases;
    }

    /**
     * @param  list<string>|null  $answer
     */
    #[DataProvider('refusals')]
    public function test_a_refused_destination_is_recorded_without_sending(string $server, string $url, ?array $answer, string $class, string $code): void
    {
        $db = $this->httpDatabase($server);
        $this->application()->forgetInstance(DestinationGuard::class);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $answer === null ? $this->dns->fail($host) : $this->dns->answer($host, ...$answer);

        $id = $this->sendTo($db, $url);

        self::assertSame([$class === 'transient' ? 'pending' : 'dead_lettered', $class, $code], $this->outcome($db, $id));
        $attempt = $this->attempts($db, $id)[0];
        self::assertNull($attempt['duration_ms'], 'Nothing was sent.');
        self::assertNull($attempt['http_status']);
        self::assertEquals(1, $attempt['secret_version']);
    }

    #[DataProvider('engines')]
    public function test_a_missing_host_name_is_also_logged_as_a_warning(string $server): void
    {
        $db = $this->httpDatabase($server);
        $this->application()->forgetInstance(DestinationGuard::class);
        $this->dns->answer('missing.test');

        $this->sendTo($db, 'https://missing.test/');

        self::assertContains('warning messaging.endpoint.host_not_found', $this->logger->lines);
    }

    #[DataProvider('engines')]
    public function test_a_secret_that_cannot_be_decrypted_stops_the_delivery(string $server): void
    {
        $db = $this->httpDatabase($server);
        $receiver = $this->receiver();

        $id = $this->sendTo($db, $receiver->url(), ['secret_encrypted' => 'not something this key encrypted']);

        self::assertSame(['dead_lettered', 'configuration', 'secret_decrypt_failed'], $this->outcome($db, $id));
        self::assertSame([], $receiver->requests(), 'There is no unsigned mode.');
    }
}
