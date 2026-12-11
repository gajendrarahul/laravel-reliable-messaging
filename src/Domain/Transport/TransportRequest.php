<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Transport;

/**
 * One request to send. Address pinning, response limits and signature headers
 * are added with the HTTP transport.
 */
final readonly class TransportRequest
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $url,
        public array $headers,
        public string $body,
        public int $connectTimeoutSeconds,
        public int $timeoutSeconds,
    ) {}
}
