<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support\Receiver;

/** One request as the receiver saw it on the wire. */
final readonly class ReceivedRequest
{
    /**
     * @param  array<string, string>  $headers  names in lower case
     */
    public function __construct(
        public string $method,
        public string $target,
        public array $headers,
        public string $body,
    ) {}

    public function header(string $name): string
    {
        return $this->headers[$name] ?? '';
    }
}
