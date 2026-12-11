<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Transport\Destination;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;

/**
 * Decides, just before each request, whether its URL may be reached and which
 * addresses the connection must use. This is the protection against server-side
 * request forgery (docs/security/ssrf-protection.md).
 *
 * @internal
 */
interface DestinationGuard
{
    /**
     * @return Destination|FailureCode the checked destination, or why it is refused
     */
    public function check(string $url, bool $endpointAllowsInsecureHttp): Destination|FailureCode;
}
