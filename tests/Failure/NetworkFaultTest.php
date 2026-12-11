<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\Receiver;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Network faults between a worker and a healthy receiver, made by Toxiproxy.
 * All of them are worth trying again.
 */
final class NetworkFaultTest extends HttpDeliveryTestCase
{
    private ?string $proxy = null;

    protected function tearDown(): void
    {
        if ($this->proxy !== null) {
            $this->api('DELETE', "/proxies/{$this->proxy}");
            $this->proxy = null;
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string, string, array<string, int>, string}> engine, toxic, direction, its settings, failure code
     */
    public static function faults(): array
    {
        $faults = [
            'connection reset' => ['reset_peer', 'downstream', ['timeout' => 0], 'connection_reset'],
            // The request never arrives, so nothing ever comes back.
            'request swallowed' => ['timeout', 'upstream', ['timeout' => 0], 'request_timeout'],
            'too slow' => ['latency', 'downstream', ['latency' => 3000], 'request_timeout'],
            'answer cut off' => ['limit_data', 'downstream', ['bytes' => 20], 'connection_reset'],
        ];
        $cases = [];

        foreach (TestServers::cases() as $engine => [$server]) {
            foreach ($faults as $name => [$toxic, $direction, $settings, $code]) {
                $cases["{$name} @{$engine}"] = [$server, $toxic, $direction, $settings, $code];
            }
        }

        return $cases;
    }

    /**
     * @param  array<string, int>  $settings
     */
    #[DataProvider('faults')]
    public function test_a_network_fault_is_transient(string $server, string $toxic, string $direction, array $settings, string $code): void
    {
        if (! getenv('LRM_TEST_TOXIPROXY_PORT')) {
            self::markTestSkipped('LRM_TEST_TOXIPROXY_PORT is not set. Start the toxiproxy service and set it to run this test.');
        }

        $db = $this->httpDatabase($server);
        // Plain HTTP, so each fault hits the request itself and not the TLS handshake.
        $receiver = $this->plainReceiver();
        $port = $this->proxyTo($receiver->port);
        $this->api('POST', "/proxies/{$this->proxy}/toxics", ['type' => $toxic, 'stream' => $direction, 'attributes' => $settings]);

        $id = $this->sendTo($db, 'http://'.Receiver::HOST.":{$port}/hook", ['allow_insecure_http' => true, 'timeout_seconds' => 1]);

        self::assertSame(['pending', 'transient', $code], $this->outcome($db, $id));
    }

    /** @return int the port to send to */
    private function proxyTo(int $port): int
    {
        $this->proxy = 'lrm-'.bin2hex(random_bytes(6));
        $created = $this->api('POST', '/proxies', ['name' => $this->proxy, 'listen' => '127.0.0.1:0', 'upstream' => "127.0.0.1:{$port}"]);
        $listen = $created['listen'] ?? null;
        self::assertIsString($listen);

        return (int) substr($listen, (int) strrpos($listen, ':') + 1);
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array<array-key, mixed>
     */
    private function api(string $method, string $path, ?array $body = null): array
    {
        $answer = file_get_contents('http://127.0.0.1:'.getenv('LRM_TEST_TOXIPROXY_PORT').$path, false, stream_context_create(['http' => [
            'method' => $method,
            'header' => 'Content-Type: application/json',
            'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
            'timeout' => 5,
        ]]));
        self::assertNotFalse($answer, "Toxiproxy refused {$method} {$path}.");
        $decoded = json_decode($answer, true);

        return is_array($decoded) ? $decoded : [];
    }
}
