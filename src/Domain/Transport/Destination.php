<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Transport;

/** Where a request may go: the addresses that were checked, and nowhere else. */
final readonly class Destination
{
    /**
     * @param  non-empty-list<string>  $addresses  IP addresses, without brackets
     * @param  string  $url  the URL to request: the one that was checked, with its host normalized
     */
    public function __construct(
        public array $addresses,
        public int $port,
        public bool $allowInsecureHttp,
        public string $url,
    ) {}
}
