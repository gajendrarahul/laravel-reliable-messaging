<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Transport\Destination;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\BasicDestinationGuard;
use Gajendrarahul\ReliableMessaging\Testing\StaticDnsResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The interim guard. The security phase replaces it and brings the full attack table. */
final class BasicDestinationGuardTest extends TestCase
{
    /**
     * The blocked ranges of docs/security/ssrf-protection.md.
     *
     * @return array<string, array{string}>
     */
    public static function internalAddresses(): array
    {
        $addresses = [
            '0.0.0.0', '0.255.255.255',
            '10.0.0.0', '10.255.255.255',
            '100.64.0.0', '100.127.255.255',
            '127.0.0.1', '127.255.255.254',
            '169.254.0.1', '169.254.169.254',
            '172.16.0.0', '172.31.255.255',
            '192.0.0.1', '192.0.2.1', '192.168.0.0', '192.168.255.255',
            '198.18.0.1', '198.19.255.255', '198.51.100.1', '203.0.113.1',
            '224.0.0.1', '239.255.255.255',
            '240.0.0.1', '255.255.255.255',
            '::', '::1',
            '::ffff:127.0.0.1', '::ffff:7f00:1', '::ffff:8.8.8.8',
            '64:ff9b::a00:1', '64:ff9b:1::1',
            '2002:a00:1::',
            'fc00::1', 'fd00:ec2::254', 'fe80::1', 'fec0::1', 'ff02::1',
            '100::1', '2001:db8::1',
        ];

        return array_combine($addresses, array_map(static fn (string $a): array => [$a], $addresses));
    }

    #[DataProvider('internalAddresses')]
    public function test_a_name_resolving_to_an_internal_address_is_refused(string $address): void
    {
        $dns = (new StaticDnsResolver)->answer('internal.test', $address);

        self::assertSame(FailureCode::SsrfBlockedIp, $this->guard($dns)->check('https://internal.test/', false));
    }

    #[DataProvider('internalAddresses')]
    public function test_an_internal_address_written_in_the_url_is_refused(string $address): void
    {
        $host = str_contains($address, ':') ? "[{$address}]" : $address;

        self::assertSame(FailureCode::SsrfBlockedIp, $this->guard()->check("https://{$host}/", false));
    }

    public function test_every_address_of_a_public_host_is_pinned(): void
    {
        $dns = (new StaticDnsResolver)->answer('api.example.com', '93.184.216.34', '2606:4700::1111');

        self::assertEquals(
            new Destination(['93.184.216.34', '2606:4700::1111'], 443, false),
            $this->guard($dns)->check('https://API.Example.com/hooks?x=1', false),
        );
    }

    public function test_one_internal_address_among_public_ones_is_enough(): void
    {
        $dns = (new StaticDnsResolver)->answer('mixed.test', '93.184.216.34', '10.0.0.1');

        self::assertSame(FailureCode::SsrfBlockedIp, $this->guard($dns)->check('https://mixed.test/', false));
    }

    public function test_a_public_address_written_in_the_url_is_used_as_it_is(): void
    {
        self::assertEquals(new Destination(['93.184.216.34'], 443, false), $this->guard()->check('https://93.184.216.34/', false));
        self::assertEquals(new Destination(['2606:4700::1111'], 443, false), $this->guard()->check('https://[2606:4700::1111]/', false));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badUrls(): array
    {
        $urls = [
            'not a URL' => 'example',
            'no host' => 'https:///path',
            'another scheme' => 'ftp://example.com/',
            'a local file' => 'file://localhost/etc/passwd',
            'a user name' => 'https://user@example.com/',
            'a password' => 'https://user:secret@example.com/',
            'a fragment' => 'https://example.com/#part',
            'a space' => 'https://exa mple.com/',
            'a backslash' => 'https://example.com\\@internal/',
            'a line break' => "https://example.com/\r\nHost: internal",
            'an encoded host' => 'https://%6c%6fcalhost/',
            'a trailing dot' => 'https://localhost./',
            // curl reads each of these as 127.0.0.1.
            'a decimal address' => 'https://2130706433/',
            'a shortened address' => 'https://127.1/',
            'a hexadecimal address' => 'https://0x7f000001/',
            'a hexadecimal part' => 'https://0x7f.0x1/',
            'an octal address' => 'https://0177.0.0.01/',
            'an IPv6 zone' => 'https://[fe80::1%25eth0]/',
            'brackets around a name' => 'https://[localhost]/',
        ];

        return array_map(static fn (string $url): array => [$url], $urls);
    }

    #[DataProvider('badUrls')]
    public function test_a_url_that_could_be_read_two_ways_is_refused(string $url): void
    {
        self::assertSame(FailureCode::InvalidUrl, $this->guard()->check($url, false));
    }

    public function test_names_that_do_not_resolve(): void
    {
        $dns = (new StaticDnsResolver)->answer('missing.test')->fail('silent.test');

        self::assertSame(FailureCode::DnsNxdomain, $this->guard($dns)->check('https://missing.test/', false));
        self::assertSame(FailureCode::DnsTemporaryFailure, $this->guard($dns)->check('https://silent.test/', false));
    }

    /**
     * @return array<string, array{bool, bool, bool}> global flag, endpoint flag, allowed
     */
    public static function insecureFlags(): array
    {
        return [
            'neither' => [false, false, false],
            'global only' => [true, false, false],
            'endpoint only' => [false, true, false],
            'both' => [true, true, true],
        ];
    }

    #[DataProvider('insecureFlags')]
    public function test_plain_http_needs_both_flags(bool $global, bool $endpoint, bool $allowed): void
    {
        $checked = (new BasicDestinationGuard(new StaticDnsResolver, $global, [443]))->check('http://example.com/', $endpoint);

        self::assertEquals($allowed ? new Destination(['93.184.216.34'], 80, true) : FailureCode::InsecureScheme, $checked);
    }

    public function test_only_listed_ports_are_allowed(): void
    {
        $guard = new BasicDestinationGuard(new StaticDnsResolver, false, [443, 8443]);

        self::assertInstanceOf(Destination::class, $guard->check('https://example.com:8443/', false));
        self::assertSame(FailureCode::SsrfBlockedPort, $guard->check('https://example.com:22/', false));
        // Port 80 comes with plain http only.
        self::assertSame(FailureCode::SsrfBlockedPort, $guard->check('https://example.com:80/', false));
    }

    private function guard(?StaticDnsResolver $dns = null): BasicDestinationGuard
    {
        return new BasicDestinationGuard($dns ?? new StaticDnsResolver, false, [443]);
    }
}
