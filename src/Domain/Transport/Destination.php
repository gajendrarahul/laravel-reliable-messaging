<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Transport;

/** Where a request may go: the addresses that were checked, and nowhere else. */
final readonly class Destination
{
    /**
     * @param  non-empty-list<string>  $addresses  IP addresses, without brackets
     */
    public function __construct(
        public array $addresses,
        public int $port,
        public bool $allowInsecureHttp,
    ) {}
}
