<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Security;

use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;
use Gajendrarahul\ReliableMessaging\Domain\Security\IpRangePolicy;
use Gajendrarahul\ReliableMessaging\Domain\Security\UrlPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\DnsResolutionFailed;
use Gajendrarahul\ReliableMessaging\Domain\Transport\Destination;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;

/**
 * Steps 1 to 6 of docs/security/ssrf-protection.md, run before every attempt: read
 * the URL strictly, check the scheme and the port, find every address of the host,
 * refuse the request if any of them is internal, and hand the checked addresses to
 * the transport, which connects to those and no others. Step 7, comparing the address
 * that was really used, is in the transport.
 */
final class SsrfGuard implements DestinationGuard
{
    /**
     * @param  list<int>  $allowedPorts
     */
    public function __construct(
        private readonly UrlPolicy $urls,
        private readonly IpRangePolicy $ips,
        private readonly DnsResolver $dns,
        private readonly bool $allowInsecureHttp,
        private readonly array $allowedPorts,
    ) {}

    public function check(string $url, bool $endpointAllowsInsecureHttp): Destination|FailureCode
    {
        $parsed = $this->urls->parse($url);

        if ($parsed === null) {
            return FailureCode::InvalidUrl;
        }

        // Plain http needs the global flag and the endpoint's own flag.
        $insecure = $this->allowInsecureHttp && $endpointAllowsInsecureHttp;

        if ($parsed->scheme === 'http' && ! $insecure) {
            return FailureCode::InsecureScheme;
        }

        // Port 80 comes with plain http, and only with that.
        if (! in_array($parsed->port, $parsed->scheme === 'http' ? [...$this->allowedPorts, 80] : $this->allowedPorts, true)) {
            return FailureCode::SsrfBlockedPort;
        }

        // "localhost" is this machine whatever a name server says.
        if ($parsed->isLocalName) {
            return FailureCode::SsrfBlockedIp;
        }

        $addresses = $parsed->isIpLiteral ? [$parsed->host] : $this->resolve($parsed->host);

        if ($addresses instanceof FailureCode) {
            return $addresses;
        }

        // One internal address is enough: the connection could go to any of them.
        foreach ($addresses as $address) {
            if ($this->ips->isBlocked($address)) {
                return FailureCode::SsrfBlockedIp;
            }
        }

        return new Destination($addresses, $parsed->port, $insecure, $parsed->url);
    }

    /**
     * @return non-empty-list<string>|FailureCode
     */
    private function resolve(string $host): array|FailureCode
    {
        try {
            $addresses = array_values(array_unique($this->dns->resolve($host)));
        } catch (DnsResolutionFailed) {
            return FailureCode::DnsTemporaryFailure;
        }

        return $addresses === [] ? FailureCode::DnsNxdomain : $addresses;
    }
}
