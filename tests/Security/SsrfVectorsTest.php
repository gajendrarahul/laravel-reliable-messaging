<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Security;

use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;
use Gajendrarahul\ReliableMessaging\Domain\Security\IpRangePolicy;
use Gajendrarahul\ReliableMessaging\Domain\Security\UrlPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Transport\Destination;
use Gajendrarahul\ReliableMessaging\Domain\Transport\FailureCode;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\SsrfGuard;
use Gajendrarahul\ReliableMessaging\Testing\StaticDnsResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The table of docs/security/ssrf-protection.md, "Verification (P7)". */
final class SsrfVectorsTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function internalAddresses(): array
    {
        return IpRangePolicyTest::blocked();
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
        $checked = $this->guard()->check("https://{$host}/", false);

        // Either blocked as internal, or refused as unreadable ("::ffff:7f00:1" is fine, "0.1.2.3" too).
        self::assertContains($checked, [FailureCode::SsrfBlockedIp, FailureCode::InvalidUrl]);
    }

    public function test_every_address_of_a_public_host_is_pinned_and_the_url_is_normalized(): void
    {
        $dns = (new StaticDnsResolver)->answer('api.example.com', '93.184.216.34', '2606:4700::1111');

        self::assertEquals(
            new Destination(['93.184.216.34', '2606:4700::1111'], 443, false, 'https://api.example.com/hooks?x=1'),
            $this->guard($dns)->check('HTTPS://API.Example.COM./hooks?x=1', false),
        );
    }

    public function test_the_name_that_is_resolved_is_the_normalized_one(): void
    {
        if (! extension_loaded('intl')) {
            self::markTestSkipped('The intl extension is not installed (a polyfill is not enough).');
        }

        $asked = [];
        $dns = new class($asked) implements DnsResolver
        {
            /** @param  list<string>  $asked */
            public function __construct(public array &$asked) {}

            public function resolve(string $host): array
            {
                $this->asked[] = $host;

                return ['93.184.216.34'];
            }
        };

        $this->guard($dns)->check("https://B\u{fc}cher.EXAMPLE./", false);

        self::assertSame(['xn--bcher-kva.example'], $asked);
    }

    public function test_an_international_name_is_requested_as_ascii(): void
    {
        if (! extension_loaded('intl')) {
            self::markTestSkipped('The intl extension is not installed (a polyfill is not enough).');
        }

        $dns = (new StaticDnsResolver)->answer('xn--bcher-kva.example', '93.184.216.34');
        $checked = $this->guard($dns)->check("https://b\u{fc}cher.example/x", false);

        self::assertInstanceOf(Destination::class, $checked);
        self::assertSame('https://xn--bcher-kva.example/x', $checked->url);
    }

    public function test_without_the_intl_extension_an_international_name_is_refused(): void
    {
        $guard = new SsrfGuard(new UrlPolicy(idnAvailable: false), new IpRangePolicy, new StaticDnsResolver, false, [443]);

        self::assertSame(FailureCode::InvalidUrl, $guard->check("https://b\u{fc}cher.example/", false));
    }

    public function test_one_internal_address_among_public_ones_is_enough(): void
    {
        foreach ([['93.184.216.34', '10.0.0.1'], ['10.0.0.1', '93.184.216.34'], ['2606:4700::1111', '::1'], ['93.184.216.34', '::ffff:7f00:1']] as $answer) {
            $dns = (new StaticDnsResolver)->answer('mixed.test', ...$answer);

            self::assertSame(FailureCode::SsrfBlockedIp, $this->guard($dns)->check('https://mixed.test/', false), implode(',', $answer));
        }
    }

    public function test_a_public_address_written_in_the_url_is_used_as_it_is_and_not_resolved(): void
    {
        $dns = (new StaticDnsResolver)->fail('93.184.216.34');

        self::assertEquals(new Destination(['93.184.216.34'], 443, false, 'https://93.184.216.34/'), $this->guard($dns)->check('https://93.184.216.34/', false));
        self::assertEquals(new Destination(['2606:4700::1111'], 443, false, 'https://[2606:4700::1111]/'), $this->guard($dns)->check('https://[2606:4700::1111]/', false));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function localNames(): array
    {
        $hosts = ['localhost', 'localhost.', 'LOCALHOST', 'LocalHost.', 'app.localhost', 'a.b.localhost.'];

        return array_combine($hosts, array_map(static fn (string $h): array => [$h], $hosts));
    }

    /** Whatever a resolver would say, "localhost" is this machine. */
    #[DataProvider('localNames')]
    public function test_localhost_is_refused_even_if_dns_says_otherwise(string $host): void
    {
        $dns = (new StaticDnsResolver)->answer(strtolower(rtrim($host, '.')), '93.184.216.34');

        self::assertSame(FailureCode::SsrfBlockedIp, $this->guard($dns)->check("https://{$host}/", false));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badUrls(): array
    {
        return array_map(static fn (array $row): array => $row, UrlPolicyTest::rejected());
    }

    #[DataProvider('badUrls')]
    public function test_a_url_that_could_be_read_two_ways_is_refused(string $url): void
    {
        self::assertSame(FailureCode::InvalidUrl, $this->guard()->check($url, true));
    }

    public function test_an_address_that_a_resolver_gives_in_a_strange_form_is_refused(): void
    {
        foreach (['127.1', '0x7f000001', '2130706433', 'localhost', '', ' 127.0.0.1', '10.0.0.1/8', 'fe80::1%eth0'] as $strange) {
            $resolver = new class($strange) implements DnsResolver
            {
                public function __construct(private readonly string $answer) {}

                public function resolve(string $host): array
                {
                    return [$this->answer];
                }
            };

            self::assertSame(FailureCode::SsrfBlockedIp, $this->guard($resolver)->check('https://strange.test/', false), $strange);
        }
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
        return ['neither' => [false, false, false], 'global only' => [true, false, false], 'endpoint only' => [false, true, false], 'both' => [true, true, true]];
    }

    #[DataProvider('insecureFlags')]
    public function test_plain_http_needs_both_flags(bool $global, bool $endpoint, bool $allowed): void
    {
        $checked = $this->guard(allowInsecureHttp: $global)->check('http://example.com/', $endpoint);

        self::assertEquals($allowed ? new Destination(['93.184.216.34'], 80, true, 'http://example.com/') : FailureCode::InsecureScheme, $checked);
    }

    public function test_the_insecure_flags_do_not_let_a_private_address_through(): void
    {
        $dns = (new StaticDnsResolver)->answer('internal.test', '10.0.0.1');

        self::assertSame(FailureCode::SsrfBlockedIp, $this->guard($dns, allowInsecureHttp: true)->check('http://internal.test/', true));
    }

    public function test_only_listed_ports_are_allowed(): void
    {
        $guard = $this->guard(allowedPorts: [443, 8443]);

        self::assertInstanceOf(Destination::class, $guard->check('https://example.com:8443/', false));
        foreach ([22, 25, 80, 3306, 5432, 6379, 9200, 11211, 65535] as $port) {
            self::assertSame(FailureCode::SsrfBlockedPort, $guard->check("https://example.com:{$port}/", false), (string) $port);
        }
    }

    public function test_port_80_comes_with_plain_http_only(): void
    {
        $guard = $this->guard(allowInsecureHttp: true);

        self::assertSame(FailureCode::SsrfBlockedPort, $guard->check('https://example.com:80/', true));
        self::assertInstanceOf(Destination::class, $guard->check('http://example.com:80/', true));
        self::assertInstanceOf(Destination::class, $guard->check('http://example.com/', true));
        self::assertSame(FailureCode::SsrfBlockedPort, $guard->check('http://example.com:8080/', true));
    }

    public function test_the_port_is_checked_before_the_name_is_resolved(): void
    {
        $dns = (new StaticDnsResolver)->fail('example.com');

        self::assertSame(FailureCode::SsrfBlockedPort, $this->guard($dns)->check('https://example.com:22/', false));
    }

    public function test_an_allowed_range_opens_internal_addresses_inside_it_only(): void
    {
        $dns = (new StaticDnsResolver)
            ->answer('inside.test', '10.20.0.5')
            ->answer('outside.test', '10.21.0.5')
            ->answer('both.test', '10.20.0.5', '10.21.0.5')
            ->answer('metadata.test', '169.254.169.254')
            ->answer('loopback.test', '127.0.0.1');
        $guard = $this->guard($dns, allowed: ['10.20.0.0/16']);

        self::assertEquals(new Destination(['10.20.0.5'], 443, false, 'https://inside.test/'), $guard->check('https://inside.test/', false));
        self::assertSame(FailureCode::SsrfBlockedIp, $guard->check('https://outside.test/', false));
        self::assertSame(FailureCode::SsrfBlockedIp, $guard->check('https://both.test/', false));
        self::assertSame(FailureCode::SsrfBlockedIp, $guard->check('https://metadata.test/', false));
        self::assertSame(FailureCode::SsrfBlockedIp, $guard->check('https://loopback.test/', false));
        self::assertEquals(new Destination(['10.20.0.9'], 443, false, 'https://10.20.0.9/'), $guard->check('https://10.20.0.9/', false));
    }

    public function test_an_extra_blocked_range_refuses_a_public_address(): void
    {
        $dns = (new StaticDnsResolver)->answer('partner.test', '93.184.216.34')->answer('other.test', '8.8.8.8');
        $guard = $this->guard($dns, extra: ['93.184.216.0/24']);

        self::assertSame(FailureCode::SsrfBlockedIp, $guard->check('https://partner.test/', false));
        self::assertSame(FailureCode::SsrfBlockedIp, $guard->check('https://93.184.216.34/', false));
        self::assertInstanceOf(Destination::class, $guard->check('https://other.test/', false));
    }

    public function test_the_metadata_address_cannot_be_allowed(): void
    {
        $this->expectException(InvalidConfiguration::class);

        $this->guard(allowed: ['169.254.0.0/16']);
    }

    /**
     * @param  list<string>  $allowed
     * @param  list<string>  $extra
     * @param  list<int>  $allowedPorts
     */
    private function guard(?DnsResolver $dns = null, bool $allowInsecureHttp = false, array $allowed = [], array $extra = [], array $allowedPorts = [443]): DestinationGuard
    {
        return new SsrfGuard(new UrlPolicy, new IpRangePolicy($allowed, $extra), $dns ?? new StaticDnsResolver, $allowInsecureHttp, $allowedPorts);
    }
}
