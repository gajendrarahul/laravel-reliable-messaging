<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Security;

use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\DnsResolutionFailed;
use Gajendrarahul\ReliableMessaging\Domain\Transport\Destination;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;

/**
 * INTERIM protection against requests to internal addresses. It is replaced by
 * the full SSRF guard, and the package is not releasable before that.
 *
 * It resolves the host, refuses the request if any address is not public, and
 * returns the addresses for the connection to be pinned to. It has no allow or
 * block lists and leans on PHP's address filters instead of its own table
 * (docs/security/ssrf-protection.md).
 */
final class BasicDestinationGuard implements DestinationGuard
{
    /** Ranges that must not be reached and that PHP's filters let through. */
    private const ALSO_BLOCKED = [
        ['224.0.0.0', 4],       // multicast
        ['ff00::', 8],          // multicast
        ['::ffff:0:0', 96],     // IPv4-mapped
        ['64:ff9b::', 96],      // NAT64, which reaches an embedded IPv4 address
        ['64:ff9b:1::', 48],    // local-use NAT64
        ['2002::', 16],         // 6to4, which reaches an embedded IPv4 address
        ['fec0::', 10],         // site-local (deprecated, still routed internally)
    ];

    /**
     * @param  list<int>  $allowedPorts
     */
    public function __construct(
        private readonly DnsResolver $dns,
        private readonly bool $allowInsecureHttp,
        private readonly array $allowedPorts,
    ) {}

    public function check(string $url, bool $endpointAllowsInsecureHttp): Destination|FailureCode
    {
        // Visible ASCII only: parsers disagree about anything else.
        if (strlen($url) > 2048 || preg_match('/\A[\x21-\x7e]+\z/', $url) !== 1 || str_contains($url, '\\') || str_contains($url, '#')) {
            return FailureCode::InvalidUrl;
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return FailureCode::InvalidUrl;
        }

        $scheme = strtolower($parts['scheme']);
        $insecure = $this->allowInsecureHttp && $endpointAllowsInsecureHttp;

        if ($scheme !== 'https' && $scheme !== 'http') {
            return FailureCode::InvalidUrl;
        }

        if ($scheme === 'http' && ! $insecure) {
            return FailureCode::InsecureScheme;
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        if (! in_array($port, $insecure ? [...$this->allowedPorts, 80] : $this->allowedPorts, true)) {
            return FailureCode::SsrfBlockedPort;
        }

        $addresses = $this->addresses(strtolower($parts['host']));

        if ($addresses instanceof FailureCode) {
            return $addresses;
        }

        // One internal address is enough: the connection could go to any of them.
        foreach ($addresses as $address) {
            if (! self::isPublic($address)) {
                return FailureCode::SsrfBlockedIp;
            }
        }

        return new Destination($addresses, $port, $insecure);
    }

    /**
     * @return non-empty-list<string>|FailureCode
     */
    private function addresses(string $host): array|FailureCode
    {
        if (str_starts_with($host, '[')) {
            $address = substr($host, 1, -1);

            return str_ends_with($host, ']') && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                ? [$address]
                : FailureCode::InvalidUrl;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return [$host];
        }

        // A name ending in a number ("2130706433", "127.1", "0x7f.1") is read
        // by curl as an IPv4 address, whatever DNS says.
        if (preg_match('/\A[a-z0-9_-]+(\.[a-z0-9_-]+)*\z/', $host) !== 1
            || preg_match('/(\A|\.)(\d+|0x[0-9a-f]*)\z/', $host) === 1) {
            return FailureCode::InvalidUrl;
        }

        try {
            $addresses = $this->dns->resolve($host);
        } catch (DnsResolutionFailed) {
            return FailureCode::DnsTemporaryFailure;
        }

        return $addresses === [] ? FailureCode::DnsNxdomain : $addresses;
    }

    private static function isPublic(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $binary = (string) inet_pton($address);

        foreach (self::ALSO_BLOCKED as [$network, $bits]) {
            $prefix = (string) inet_pton($network);

            if (strlen($prefix) === strlen($binary) && self::samePrefix($binary, $prefix, $bits)) {
                return false;
            }
        }

        return true;
    }

    private static function samePrefix(string $a, string $b, int $bits): bool
    {
        $bytes = intdiv($bits, 8);

        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }

        $remaining = $bits % 8;

        return $remaining === 0 || (ord($a[$bytes]) >> (8 - $remaining)) === (ord($b[$bytes]) >> (8 - $remaining));
    }
}
