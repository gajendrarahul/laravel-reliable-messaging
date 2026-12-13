<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Security;

/**
 * A URL that passed {@see UrlPolicy}, in the one form that is safe to hand to
 * the transport: it cannot be read two ways.
 */
final readonly class ParsedUrl
{
    /**
     * @param  string  $host  lower case ASCII; an IP address is written without brackets
     * @param  int  $port  explicit or the default of the scheme
     * @param  string  $url  the URL to request, with the normalized host
     */
    public function __construct(
        public string $scheme,
        public string $host,
        public int $port,
        public bool $isIpLiteral,
        public bool $isLocalName,
        public string $url,
    ) {}
}
