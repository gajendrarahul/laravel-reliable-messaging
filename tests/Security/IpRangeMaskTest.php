<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Security;

use Gajendrarahul\ReliableMessaging\Domain\Security\IpRangePolicy;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The arithmetic of a range: the network a prefix length leaves, for every length that is not a whole
 * number of bytes too, and the exact reasons a bad range is refused. A range that is one bit too wide
 * allows a neighbour; one bit too narrow blocks a legitimate receiver.
 */
final class IpRangeMaskTest extends TestCase
{
    /**
     * @return array<string, array{int}>
     */
    public static function ipv4Prefixes(): array
    {
        $cases = [];

        for ($bits = 0; $bits <= 32; $bits++) {
            $cases["/{$bits}"] = [$bits];
        }

        return $cases;
    }

    #[DataProvider('ipv4Prefixes')]
    public function test_an_ipv4_range_keeps_exactly_its_prefix_bits(int $bits): void
    {
        // Metadata cannot be allowed, so choose an address outside it for every length that does not reach it.
        $address = '203.113.99.177';
        $mask = $bits === 0 ? 0 : (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
        $expected = long2ip((int) ip2long($address) & $mask).'/'.$bits;

        if ($bits <= 16) {
            // Wide enough to cover 169.254.169.254 only when the prefix reaches it.
            $covers = ((int) ip2long('169.254.169.254') & $mask) === ((int) ip2long($address) & $mask);

            if ($covers) {
                $this->expectException(InvalidConfiguration::class);
            }
        }

        $policy = new IpRangePolicy([$address.'/'.$bits]);

        self::assertSame([$expected], $policy->allowedRanges());
    }

    public function test_the_edges_of_a_range_that_stops_inside_a_byte(): void
    {
        $policy = new IpRangePolicy(['203.0.113.128/25']);

        self::assertTrue($policy->isBlocked('203.0.113.127'), 'one below the range stays blocked');
        self::assertFalse($policy->isBlocked('203.0.113.128'));
        self::assertFalse($policy->isBlocked('203.0.113.255'));

        $narrow = new IpRangePolicy(['10.1.2.4/30']);

        self::assertTrue($narrow->isBlocked('10.1.2.3'));
        self::assertFalse($narrow->isBlocked('10.1.2.4'));
        self::assertFalse($narrow->isBlocked('10.1.2.7'));
        self::assertTrue($narrow->isBlocked('10.1.2.8'));
    }

    public function test_an_ipv6_range_stops_inside_a_byte_too(): void
    {
        $policy = new IpRangePolicy(['fd12:3456:789a:bc00::/57']);

        self::assertSame(['fd12:3456:789a:bc00::/57'], $policy->allowedRanges());
        self::assertFalse($policy->isBlocked('fd12:3456:789a:bc7f:ffff:ffff:ffff:ffff'));
        self::assertTrue($policy->isBlocked('fd12:3456:789a:bc80::1'));
        // The host bits of what is written are dropped: bcff keeps only its top bit.
        self::assertSame(['fd12:3456:789a:bc80::/57'], (new IpRangePolicy(['fd12:3456:789a:bcff:1::9/57']))->allowedRanges());
    }

    public function test_a_range_that_covers_a_metadata_address_names_the_range(): void
    {
        foreach (['169.254.0.0/16', '169.0.0.0/8', '169.254.169.254', '0.0.0.0/0'] as $cidr) {
            try {
                new IpRangePolicy([$cidr]);
                self::fail("{$cidr} was accepted.");
            } catch (InvalidConfiguration $e) {
                self::assertStringContainsString('security.allowed_cidrs', $e->getMessage());
                self::assertStringContainsString('a cloud metadata address cannot be allowed, and "'.$cidr.'" covers one.', $e->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badRanges(): array
    {
        return [
            'not an address' => ['example.test', '"example.test" is not an IP address or a range such as 10.0.0.0/8.'],
            'three parts' => ['10.0.0.0/8/8', '"10.0.0.0/8/8" is not an IP address or a range such as 10.0.0.0/8.'],
            'ipv4 prefix too long' => ['10.0.0.0/33', '"10.0.0.0/33" has a prefix length outside 0 to 32.'],
            'ipv6 prefix too long' => ['fd00::/129', '"fd00::/129" has a prefix length outside 0 to 128.'],
            'prefix not a number' => ['10.0.0.0/x', '"10.0.0.0/x" has a prefix length outside 0 to 32.'],
            'prefix with a sign' => ['10.0.0.0/-1', '"10.0.0.0/-1" has a prefix length outside 0 to 32.'],
            'ipv4 prefix of 4 digits' => ['10.0.0.0/0008', '"10.0.0.0/0008" has a prefix length outside 0 to 32.'],
        ];
    }

    #[DataProvider('badRanges')]
    public function test_a_bad_range_is_refused_with_the_range_and_the_reason(string $cidr, string $reason): void
    {
        foreach (['security.extra_blocked_cidrs', 'security.allowed_cidrs'] as $key) {
            try {
                $key === 'security.allowed_cidrs' ? new IpRangePolicy([$cidr]) : new IpRangePolicy([], [$cidr]);
                self::fail("{$cidr} was accepted.");
            } catch (InvalidConfiguration $e) {
                self::assertStringContainsString($key, $e->getMessage());
                self::assertStringContainsString($reason, $e->getMessage());
            }
        }
    }

    public function test_an_address_with_a_colon_is_not_taken_for_ipv4_and_text_without_one_is_not_ipv6(): void
    {
        $policy = new IpRangePolicy;

        self::assertTrue($policy->isBlocked('8.8.8.8:80'), 'a port is not part of an address');
        self::assertTrue($policy->isBlocked('abcd'), 'hexadecimal digits are not an address');
        self::assertTrue($policy->isBlocked('1234.5.6.7'));
        self::assertFalse($policy->isBlocked('8.8.8.8'));
        self::assertFalse($policy->isBlocked('2606:4700:4700::1111'));
    }
}
