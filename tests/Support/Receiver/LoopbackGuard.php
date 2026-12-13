<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support\Receiver;

use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Domain\Transport\Destination;

/**
 * Lets requests reach the test receiver on this machine, which the real guard
 * rightly refuses. It exists only in tests.
 */
final class LoopbackGuard implements DestinationGuard
{
    /**
     * @param  non-empty-list<string>  $addresses  what every host is pinned to
     */
    public function __construct(
        private readonly array $addresses = ['127.0.0.1'],
    ) {}

    public function check(string $url, bool $endpointAllowsInsecureHttp): Destination
    {
        $https = str_starts_with($url, 'https://');

        return new Destination($this->addresses, parse_url($url, PHP_URL_PORT) ?: ($https ? 443 : 80), ! $https, $url);
    }
}
