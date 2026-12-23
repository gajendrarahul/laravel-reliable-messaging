<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\Receiver;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Gajendrarahul\ReliableMessaging\Tests\Support\UsesToxiproxy;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Network faults between a worker and a healthy receiver, made by Toxiproxy.
 * All of them are worth trying again.
 */
final class NetworkFaultTest extends HttpDeliveryTestCase
{
    use UsesToxiproxy;

    protected function tearDown(): void
    {
        $this->removeProxy();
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
        $this->requireToxiproxy();
        $db = $this->httpDatabase($server);
        // Plain HTTP, so each fault hits the request itself and not the TLS handshake.
        $receiver = $this->plainReceiver();
        $port = $this->proxyTo($receiver->port);
        $this->addToxic($toxic, $direction, $settings);

        $id = $this->sendTo($db, 'http://'.Receiver::HOST.":{$port}/hook", ['allow_insecure_http' => true, 'timeout_seconds' => 1]);

        self::assertSame(['pending', 'transient', $code], $this->outcome($db, $id));
    }
}
