<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Security;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;

/**
 * Says whether a request may go to an IP address (docs/security/ssrf-protection.md).
 *
 * It compares the binary form of the address with each range, and does not
 * use regular expressions or PHP's address filters. An IPv6 address that only
 * carries an IPv4 one (mapped, NAT64, 6to4) is judged by the IPv4 address in it,
 * because that is where the connection ends up. Anything that is not a canonical
 * address is blocked: what cannot be read cannot be shown to be public.
 *
 * Order of the decision: the cloud metadata addresses and the operator's extra
 * ranges block, then an allowed range opens, then the built-in ranges block.
 * Pure.
 */
final class IpRangePolicy
{
    /** Always blocked, and refused in the allow list (also in their IPv6 spellings). */
    private const METADATA = [
        '169.254.169.254/32',
        'fd00:ec2::254/128',
        '::ffff:169.254.169.254/128',
        '64:ff9b::a9fe:a9fe/128',
        '2002:a9fe:a9fe::/48',
    ];

    private const BLOCKED = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/128',
        '::1/128',
        '100::/64',
        '2001:db8::/32',
        '3fff::/20',
        'fc00::/7',
        'fe80::/10',
        // Site-local: deprecated, and still routed inside some networks.
        'fec0::/10',
        'ff00::/8',
    ];

    /**
     * The IPv6 ranges that carry an IPv4 address: [prefix, bits, where the four bytes are].
     *
     * @var list<array{string, int, list<int>}>
     */
    private const WRAPPERS = [
        ['::ffff:0:0', 96, [12, 13, 14, 15]],          // IPv4-mapped
        ['::ffff:0:0:0', 96, [12, 13, 14, 15]],        // IPv4-translated (SIIT)
        ['64:ff9b::', 96, [12, 13, 14, 15]],           // NAT64
        ['64:ff9b:1::', 48, [6, 7, 9, 10]],            // local-use NAT64: RFC 6052 puts a zero byte between the halves
        ['2002::', 16, [2, 3, 4, 5]],                  // 6to4
        ['::', 96, [12, 13, 14, 15]],                  // IPv4-compatible (deprecated)
    ];

    /** @var list<array{string, int}> */
    private array $allowed = [];

    /** @var list<array{string, int}> */
    private array $extra = [];

    /** @var list<array{string, int}> */
    private readonly array $metadata;

    /** @var list<array{string, int}> */
    private readonly array $builtIn;

    /**
     * @param  list<string>  $allowedCidrs  ranges that may be reached although they are internal
     * @param  list<string>  $extraBlockedCidrs  ranges to refuse as well
     *
     * @throws InvalidConfiguration a range is malformed, or an allowed range covers a cloud metadata address
     */
    public function __construct(array $allowedCidrs = [], array $extraBlockedCidrs = [])
    {
        $this->metadata = array_map(fn (string $cidr): array => $this->range($cidr, 'security.metadata'), self::METADATA);
        $this->builtIn = array_map(fn (string $cidr): array => $this->range($cidr, 'security.metadata'), self::BLOCKED);

        foreach ($allowedCidrs as $cidr) {
            $range = $this->range($cidr, 'security.allowed_cidrs');

            foreach ($this->metadata as $protected) {
                if (self::overlap($range, $protected)) {
                    throw InvalidConfiguration::forKey('security.allowed_cidrs', 'a cloud metadata address cannot be allowed, and "'.$cidr.'" covers one.');
                }
            }

            $this->allowed[] = $range;
        }

        foreach ($extraBlockedCidrs as $cidr) {
            $this->extra[] = $this->range($cidr, 'security.extra_blocked_cidrs');
        }
    }

    public function isBlocked(string $address): bool
    {
        $binary = self::parse($address);

        if ($binary === null) {
            return true;
        }

        // What the connection reaches: the IPv4 address inside a wrapper, or the address itself.
        $reached = self::unwrap($binary) ?? $binary;

        foreach ([$this->metadata, $this->extra] as $ranges) {
            if (self::inAny($ranges, $binary) || self::inAny($ranges, $reached)) {
                return true;
            }
        }

        if (self::inAny($this->allowed, $reached)) {
            return false;
        }

        return self::inAny($this->builtIn, $reached);
    }

    /**
     * The allowed ranges as written back in canonical form, for the health check.
     *
     * @return list<string>
     */
    public function allowedRanges(): array
    {
        return array_map(static fn (array $range): string => (string) inet_ntop($range[0]).'/'.$range[1], $this->allowed);
    }

    /**
     * The binary form of a canonical address, or null.
     */
    private static function parse(string $address): ?string
    {
        if (preg_match('/\A(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\z/', $address) === 1) {
            return (string) inet_pton($address);
        }

        // Hexadecimal digits, colons and the dots of a trailing IPv4 part: no zone, brackets or length.
        if (preg_match('/\A[0-9A-Fa-f:.]+\z/', $address) !== 1 || ! str_contains($address, ':')) {
            return null;
        }

        $binary = @inet_pton($address);

        return $binary === false ? null : $binary;
    }

    /**
     * The four bytes of the IPv4 address that an IPv6 address carries, if it carries one.
     */
    private static function unwrap(string $binary): ?string
    {
        if (strlen($binary) !== 16) {
            return null;
        }

        foreach (self::WRAPPERS as [$prefix, $bits, $positions]) {
            if (self::contains((string) inet_pton($prefix), $bits, $binary)) {
                return $binary[$positions[0]].$binary[$positions[1]].$binary[$positions[2]].$binary[$positions[3]];
            }
        }

        return null;
    }

    /**
     * @return array{string, int} the masked network in binary, and the prefix length
     */
    private function range(string $cidr, string $key): array
    {
        $parts = explode('/', $cidr);
        $network = count($parts) <= 2 ? self::parse($parts[0]) : null;

        if ($network === null) {
            throw InvalidConfiguration::forKey($key, '"'.$cidr.'" is not an IP address or a range such as 10.0.0.0/8.');
        }

        $max = strlen($network) * 8;

        if (count($parts) === 2 && (preg_match('/\A\d{1,3}\z/', $parts[1]) !== 1 || (int) $parts[1] > $max)) {
            throw InvalidConfiguration::forKey($key, '"'.$cidr.'" has a prefix length outside 0 to '.$max.'.');
        }

        $bits = count($parts) === 2 ? (int) $parts[1] : $max;

        return [self::mask($network, $bits), $bits];
    }

    private static function mask(string $binary, int $bits): string
    {
        $whole = intdiv($bits, 8);
        $rest = $bits % 8;
        $masked = substr($binary, 0, $whole);

        if ($rest !== 0) {
            $masked .= chr(ord($binary[$whole]) & (0xFF << (8 - $rest)) & 0xFF);
        }

        return str_pad($masked, strlen($binary), "\0");
    }

    private static function contains(string $network, int $bits, string $binary): bool
    {
        return strlen($network) === strlen($binary) && self::mask($binary, $bits) === $network;
    }

    /**
     * @param  list<array{string, int}>  $ranges
     */
    private static function inAny(array $ranges, string $binary): bool
    {
        foreach ($ranges as [$network, $bits]) {
            if (self::contains($network, $bits, $binary)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{string, int}  $a
     * @param  array{string, int}  $b
     */
    private static function overlap(array $a, array $b): bool
    {
        // Ranges of different families do not share addresses; the IPv6 spellings of IPv4 are listed separately.
        if (strlen($a[0]) !== strlen($b[0])) {
            return false;
        }

        // Two ranges overlap exactly when the larger one holds the other one's first address.
        return $a[1] <= $b[1] ? self::contains($a[0], $a[1], $b[0]) : self::contains($b[0], $b[1], $a[0]);
    }
}
