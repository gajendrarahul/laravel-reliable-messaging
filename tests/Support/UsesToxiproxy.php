<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

/** A Toxiproxy proxy in front of a receiver, for a test case that calls removeProxy() in tearDown(). */
trait UsesToxiproxy
{
    private ?string $proxy = null;

    private function requireToxiproxy(): void
    {
        if (! getenv('LRM_TEST_TOXIPROXY_PORT')) {
            self::markTestSkipped('LRM_TEST_TOXIPROXY_PORT is not set. Start the toxiproxy service and set it to run this test.');
        }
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

    private function removeProxy(): void
    {
        if ($this->proxy !== null) {
            $this->api('DELETE', "/proxies/{$this->proxy}");
            $this->proxy = null;
        }
    }

    /**
     * @param  array<string, int>  $settings
     */
    private function addToxic(string $type, string $direction, array $settings): void
    {
        $this->api('POST', "/proxies/{$this->proxy}/toxics", ['name' => $type, 'type' => $type, 'stream' => $direction, 'attributes' => $settings]);
    }

    private function removeToxic(string $type): void
    {
        $this->api('DELETE', "/proxies/{$this->proxy}/toxics/{$type}");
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
