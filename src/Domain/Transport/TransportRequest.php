<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Transport;

/** One request to send (docs/api/transport-contracts.md). */
final readonly class TransportRequest
{
    /**
     * @param  non-empty-list<string>  $pinnedAddresses  the transport must connect to one of these
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $url,
        public array $pinnedAddresses,
        public int $port,
        public array $headers,
        public string $body,
        public int $connectTimeoutSeconds,
        public int $timeoutSeconds,
        public int $maxResponseBytes,
        public int $excerptBytes,
        public bool $allowInsecureHttp = false,
    ) {}
}
