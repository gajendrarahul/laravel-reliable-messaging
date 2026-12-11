<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/**
 * A framework-free view of an inbound webhook request.
 */
final readonly class InboundRequest
{
    /**
     * @param  array<string, string>  $routeParameters
     * @param  array<string, string>  $headers  names lowercased
     */
    public function __construct(
        public string $host,
        public string $path,
        public array $routeParameters,
        public array $headers,
        public string $body,
    ) {}
}
