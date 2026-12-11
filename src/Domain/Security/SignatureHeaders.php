<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Security;

/** The headers that prove who sent a request and that it was not changed. */
final readonly class SignatureHeaders
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public array $headers,
    ) {}
}
