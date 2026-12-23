<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Security;

use Gajendrarahul\ReliableMessaging\Domain\Security\IpRangePolicy;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The blocked ranges of docs/security/ssrf-protection.md: first, last and middle address of each. */
final class IpRangePolicyTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function blocked(): array
    {
        $addresses = [
            // 0.0.0.0/8
            '0.0.0.0', '0.1.2.3', '0.255.255.255',
            // 10.0.0.0/8
            '10.0.0.0', '10.128.0.1', '10.255.255.255',
            // 172.16.0.0/12
            '172.16.0.0', '172.20.5.5', '172.31.255.255',
            // 192.168.0.0/16
            '192.168.0.0', '192.168.1.1', '192.168.255.255',
            // 100.64.0.0/10
            '100.64.0.0', '100.100.100.200', '100.127.255.255',
            // 127.0.0.0/8
            '127.0.0.0', '127.0.0.1', '127.255.255.255',
            // 169.254.0.0/16
            '169.254.0.0', '169.254.169.254', '169.254.255.255',
            // 192.0.0.0/24
            '192.0.0.0', '192.0.0.192', '192.0.0.255',
            // documentation
            '192.0.2.0', '192.0.2.255', '198.51.100.0', '198.51.100.255', '203.0.113.0', '203.0.113.255',
            // 198.18.0.0/15
            '198.18.0.0', '198.19.0.1', '198.19.255.255',
            // multicast, reserved, broadcast
            '224.0.0.0', '230.1.2.3', '239.255.255.255',
            '240.0.0.0', '250.1.1.1', '255.255.255.254', '255.255.255.255',
            // IPv6
            '::', '::1',
            'fc00::', 'fd12:3456::1', 'fdff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', 'fd00:ec2::254',
            'fe80::', 'fe80::1', 'febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff',
            'fec0::1',
            'ff00::', 'ff02::1', 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff',
            '100::', '100::1', '100::ffff:ffff:ffff:ffff',
            '2001:db8::', '2001:db8::1', '2001:db8:ffff:ffff:ffff:ffff:ffff:ffff',
            // IPv4-compatible (deprecated): reaches the embedded address on some stacks
            '::7f00:1', '::a00:1',
            // IPv4-mapped, in both spellings
            '::ffff:127.0.0.1', '::ffff:7f00:1', '::ffff:10.0.0.1', '::ffff:a00:1', '::ffff:169.254.169.254',
            '0:0:0:0:0:ffff:7f00:1', '::FFFF:7F00:1',
            // NAT64 (RFC 6052) of internal addresses
            '64:ff9b::a00:1', '64:ff9b::7f00:1', '64:ff9b::a9fe:a9fe', '64:ff9b::c0a8:101',
            // local-use NAT64 (RFC 8215): where the IPv4 address sits depends on the network, so none is taken for public
            '64:ff9b:1::', '64:ff9b:1:a00::', '64:ff9b:1:a00:0:100::', '64:ff9b:1:abcd::a00:1', '64:ff9b:1:808:8:800::',
            '64:ff9b:1:ffff:ffff:ffff:ffff:ffff',
            // ISATAP (RFC 5214) of internal addresses, under any prefix and with either form of the marker
            '2606:4700::5efe:a00:1', '2606:4700::200:5efe:7f00:1', '2606:4700::5efe:a9fe:a9fe', '2606:4700::5efe:10.0.0.1',
            // ... and an internal prefix stays internal, whatever is embedded
            'fe80::5efe:808:808', 'fd00::200:5efe:808:808',
            // Teredo and the rest of the IETF protocol block 2001::/23
            '2001::', '2001:0:4136:e378:8000:63bf:f5ff:fffe', '2001:2::1', '2001:10::1', '2001:1ff:ffff:ffff:ffff:ffff:ffff:ffff',
            // the dummy prefix, SRv6 segment ids, and the old 6to4 relays
            '100:0:0:1::', '100:0:0:1:ffff:ffff:ffff:ffff', '5f00::', '5f00:ffff:ffff:ffff:ffff:ffff:ffff:ffff', '192.88.99.0', '192.88.99.255',
            // Azure's platform address looks public and is not
            '168.63.129.16', '::ffff:168.63.129.16', '64:ff9b::a83f:8110',
            // 6to4 of internal addresses
            '2002:a00:1::', '2002:7f00:1::1', '2002:a9fe:a9fe::', '2002:c0a8:101:ffff::1',
        ];

        return array_combine($addresses, array_map(static fn (string $a): array => [$a], $addresses));
    }

    #[DataProvider('blocked')]
    public function test_internal_addresses_are_blocked(string $address): void
    {
        self::assertTrue((new IpRangePolicy)->isBlocked($address), $address);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function public(): array
    {
        $addresses = [
            '1.1.1.1', '8.8.8.8', '93.184.216.34', '9.255.255.255', '11.0.0.0', '100.63.255.255', '100.128.0.0',
            '126.255.255.255', '128.0.0.0', '169.253.255.255', '169.255.0.0', '172.15.255.255', '172.32.0.0',
            '192.0.1.0', '192.167.255.255', '192.169.0.0', '198.17.255.255', '198.20.0.0', '223.255.255.255',
            '2606:4700::1111', '2a00:1450:4001::200e', '2001:4860:4860::8888',
            // NAT64 and 6to4 of public addresses reach public hosts
            '64:ff9b::808:808', '2002:808:808::1', '::ffff:8.8.8.8', '::ffff:808:808',
            // ISATAP of a public address under a public prefix
            '2606:4700::5efe:808:808',
            // the neighbours of the ranges above
            '2001:200::', '100:0:0:2::', '5eff:ffff::1', '5f01::', '192.88.98.255', '192.88.100.0', '168.63.129.15', '168.63.129.17',
        ];

        return array_combine($addresses, array_map(static fn (string $a): array => [$a], $addresses));
    }

    #[DataProvider('public')]
    public function test_public_addresses_are_allowed(string $address): void
    {
        self::assertFalse((new IpRangePolicy)->isBlocked($address), $address);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notAddresses(): array
    {
        $values = [
            'empty' => '',
            'a name' => 'localhost',
            'octal' => '0177.0.0.1',
            'hexadecimal' => '0x7f.0.0.1',
            'decimal' => '2130706433',
            'short' => '127.1',
            'with a zone' => 'fe80::1%eth0',
            'with brackets' => '[::1]',
            'with a prefix length' => '10.0.0.1/8',
            'too many parts' => '1.2.3.4.5',
            'with a space' => ' 127.0.0.1',
            'with a null byte' => "127.0.0.1\0",
        ];

        return array_map(static fn (string $v): array => [$v], $values);
    }

    /** What cannot be read as an address cannot be shown to be public, so it is blocked. */
    #[DataProvider('notAddresses')]
    public function test_anything_that_is_not_a_canonical_address_is_blocked(string $value): void
    {
        self::assertTrue((new IpRangePolicy)->isBlocked($value));
    }

    public function test_the_two_forms_of_an_address_are_judged_alike(): void
    {
        $policy = new IpRangePolicy;

        self::assertSame($policy->isBlocked('2606:4700:0:0:0:0:0:1111'), $policy->isBlocked('2606:4700::1111'));
        self::assertTrue($policy->isBlocked('0:0:0:0:0:0:0:1'));
    }

    public function test_an_allowed_range_opens_only_the_addresses_inside_it(): void
    {
        $policy = new IpRangePolicy(allowedCidrs: ['10.20.0.0/16', 'fd12:3456::/32']);

        self::assertFalse($policy->isBlocked('10.20.0.1'));
        self::assertFalse($policy->isBlocked('10.20.255.255'));
        self::assertFalse($policy->isBlocked('fd12:3456::7'));
        self::assertTrue($policy->isBlocked('10.19.255.255'));
        self::assertTrue($policy->isBlocked('10.21.0.0'));
        self::assertTrue($policy->isBlocked('127.0.0.1'));
        self::assertTrue($policy->isBlocked('fd12:3457::1'));
    }

    public function test_a_single_address_can_be_allowed_with_or_without_a_prefix_length(): void
    {
        $policy = new IpRangePolicy(allowedCidrs: ['10.1.2.3', '192.168.0.9/32', 'fd00::5']);

        self::assertFalse($policy->isBlocked('10.1.2.3'));
        self::assertFalse($policy->isBlocked('192.168.0.9'));
        self::assertFalse($policy->isBlocked('fd00::5'));
        self::assertTrue($policy->isBlocked('10.1.2.4'));
        self::assertTrue($policy->isBlocked('192.168.0.10'));
        self::assertTrue($policy->isBlocked('fd00::6'));
    }

    public function test_an_allowed_ipv4_range_also_opens_the_ipv6_spellings_of_its_addresses(): void
    {
        $policy = new IpRangePolicy(allowedCidrs: ['10.20.0.0/16']);

        self::assertFalse($policy->isBlocked('::ffff:10.20.0.1'));
        self::assertFalse($policy->isBlocked('64:ff9b::a14:1'));
        self::assertFalse($policy->isBlocked('2002:a14:1::'));
        // ... and nothing outside the range.
        self::assertTrue($policy->isBlocked('::ffff:10.21.0.1'));
        self::assertTrue($policy->isBlocked('2002:a15:1::'));
    }

    public function test_an_allowed_wrapper_range_does_not_open_what_is_inside_it(): void
    {
        // The connection ends at the embedded address, so that is what is judged.
        $policy = new IpRangePolicy(allowedCidrs: ['::ffff:127.0.0.0/104', '64:ff9b::a00:0/104']);

        self::assertTrue($policy->isBlocked('::ffff:127.0.0.1'));
        self::assertTrue($policy->isBlocked('64:ff9b::a00:1'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function metadataAllowEntries(): array
    {
        $entries = [
            'the address' => '169.254.169.254',
            'the address as /32' => '169.254.169.254/32',
            'its /24' => '169.254.169.0/24',
            'its /16' => '169.254.0.0/16',
            'everything' => '0.0.0.0/0',
            'a /1' => '128.0.0.0/1',
            'the IPv6 address' => 'fd00:ec2::254',
            'the IPv6 address as /128' => 'fd00:ec2::254/128',
            'its /64' => 'fd00:ec2::/64',
            'the unique local range' => 'fc00::/7',
            'all IPv6' => '::/0',
            'mapped metadata' => '::ffff:169.254.169.254/128',
            'mapped range covering it' => '::ffff:169.254.0.0/112',
            'NAT64 metadata' => '64:ff9b::a9fe:a9fe',
            '6to4 metadata' => '2002:a9fe:a9fe::/48',
            'the whole mapped range' => '::ffff:0:0/96',
        ];

        return array_map(static fn (string $v): array => [$v], $entries);
    }

    #[DataProvider('metadataAllowEntries')]
    public function test_the_cloud_metadata_addresses_cannot_be_allowed(string $entry): void
    {
        $this->expectException(InvalidConfiguration::class);

        new IpRangePolicy(allowedCidrs: [$entry]);
    }

    public function test_a_range_next_to_the_metadata_address_can_be_allowed_without_opening_it(): void
    {
        $policy = new IpRangePolicy(allowedCidrs: ['169.254.169.253/32', '169.254.169.255/32']);

        self::assertFalse($policy->isBlocked('169.254.169.253'));
        self::assertTrue($policy->isBlocked('169.254.169.254'));
        self::assertTrue($policy->isBlocked('::ffff:169.254.169.254'));
    }

    /**
     * @return array<string, array{string, string, string}> allowed range, address in it that stays blocked, neighbour that opens
     */
    public static function platformAddresses(): array
    {
        return [
            'Alibaba Cloud' => ['100.64.0.0/10', '100.100.100.200', '100.100.100.201'],
            'Oracle Cloud' => ['192.0.0.0/24', '192.0.0.192', '192.0.0.193'],
            'Amazon ECS' => ['169.254.170.0/24', '169.254.170.2', '169.254.170.3'],
            'Amazon EKS' => ['169.254.170.0/24', '169.254.170.23', '169.254.170.24'],
            'Amazon EKS over IPv6' => ['fd00:ec2::/122', 'fd00:ec2::23', 'fd00:ec2::24'],
            'Google Cloud over IPv6' => ['fd20:ce::/32', 'fd20:ce::254', 'fd20:ce::253'],
            'Azure' => ['168.63.129.0/24', '168.63.129.16', '168.63.129.17'],
            'an IPv6 spelling' => ['100.64.0.0/10', '::ffff:100.100.100.200', '::ffff:100.100.100.201'],
            'ISATAP' => ['100.64.0.0/10', '2606:4700::5efe:6464:64c8', '2606:4700::5efe:6464:64c9'],
            'local-use NAT64, last four bytes' => ['64:ff9b:1::/48', '64:ff9b:1:abcd::a9fe:a9fe', '64:ff9b:1:abcd::808:808'],
            'local-use NAT64, around byte 8' => ['64:ff9b:1::/48', '64:ff9b:1:a9fe:a9:fe00::', '64:ff9b:1:808:8:800::'],
        ];
    }

    /** A wide allowed range is legitimate; the credentials service inside it is not what was meant. */
    #[DataProvider('platformAddresses')]
    public function test_an_allowed_range_never_opens_a_cloud_platform_address(string $range, string $platform, string $neighbour): void
    {
        $policy = new IpRangePolicy(allowedCidrs: [$range]);

        self::assertTrue($policy->isBlocked($platform), $platform);
        self::assertFalse($policy->isBlocked($neighbour), $neighbour);
    }

    public function test_extra_blocked_ranges_add_to_the_defaults(): void
    {
        $policy = new IpRangePolicy(extraBlockedCidrs: ['93.184.216.0/24', '2606:4700::/32']);

        self::assertTrue($policy->isBlocked('93.184.216.34'));
        self::assertTrue($policy->isBlocked('2606:4700::1111'));
        self::assertTrue($policy->isBlocked('::ffff:93.184.216.34'));
        self::assertFalse($policy->isBlocked('93.184.217.1'));
        self::assertTrue($policy->isBlocked('10.0.0.1'));
    }

    public function test_an_extra_block_wins_over_an_allow(): void
    {
        $policy = new IpRangePolicy(allowedCidrs: ['10.0.0.0/8'], extraBlockedCidrs: ['10.9.0.0/16']);

        self::assertFalse($policy->isBlocked('10.8.0.1'));
        self::assertTrue($policy->isBlocked('10.9.0.1'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedRanges(): array
    {
        $entries = [
            'empty' => '',
            'a name' => 'internal.example.com',
            'no length' => '10.0.0.0/',
            'a letter as the length' => '10.0.0.0/a',
            'a negative length' => '10.0.0.0/-1',
            'a length over 32' => '10.0.0.0/33',
            'a length over 128' => 'fd00::/129',
            'two slashes' => '10.0.0.0/8/8',
            'a short address' => '10/8',
            'an octal address' => '010.0.0.0/8',
            'a space' => '10.0.0.0 /8',
        ];

        return array_map(static fn (string $v): array => [$v], $entries);
    }

    #[DataProvider('malformedRanges')]
    public function test_a_malformed_allowed_range_is_refused(string $entry): void
    {
        $this->expectException(InvalidConfiguration::class);

        new IpRangePolicy(allowedCidrs: [$entry]);
    }

    #[DataProvider('malformedRanges')]
    public function test_a_malformed_blocked_range_is_refused(string $entry): void
    {
        $this->expectException(InvalidConfiguration::class);

        new IpRangePolicy(extraBlockedCidrs: [$entry]);
    }

    public function test_host_bits_in_a_range_are_ignored(): void
    {
        $policy = new IpRangePolicy(allowedCidrs: ['10.20.30.40/16']);

        self::assertFalse($policy->isBlocked('10.20.0.1'));
        self::assertTrue($policy->isBlocked('10.21.0.1'));
    }

    public function test_it_names_the_allowed_ranges_for_the_health_check(): void
    {
        self::assertSame([], (new IpRangePolicy)->allowedRanges());
        self::assertSame(['10.20.0.0/16', 'fd00::5/128'], (new IpRangePolicy(allowedCidrs: ['10.20.30.40/16', 'fd00::5']))->allowedRanges());
    }

    /**
     * docs/security/ssrf-protection.md: PHP's filters are only an extra assertion, never the control.
     * Wherever they call an address private or reserved, the policy must agree.
     */
    public function test_it_is_never_more_open_than_php_filters_over_the_whole_ipv4_space(): void
    {
        $policy = new IpRangePolicy;

        for ($a = 0; $a < 256; $a++) {
            for ($b = 0; $b < 256; $b++) {
                foreach (["{$a}.{$b}.0.0", "{$a}.{$b}.0.1", "{$a}.{$b}.128.7", "{$a}.{$b}.255.255"] as $address) {
                    $php = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);

                    if ($php === false) {
                        self::assertTrue($policy->isBlocked($address), $address);
                    }
                }
            }
        }
    }
}
