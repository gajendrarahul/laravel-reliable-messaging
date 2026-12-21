<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Security;

use Gajendrarahul\ReliableMessaging\Domain\Security\UrlPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UrlPolicyTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, int, bool}> url, scheme, host, port, is an IP literal
     */
    public static function accepted(): array
    {
        return [
            'plain' => ['https://example.com/hooks', 'https', 'example.com', 443, false],
            'upper case is folded' => ['HTTPS://API.Example.COM/Path?X=1', 'https', 'api.example.com', 443, false],
            'a port' => ['https://example.com:8443/', 'https', 'example.com', 8443, false],
            'the default port written out' => ['https://example.com:443/', 'https', 'example.com', 443, false],
            'http' => ['http://example.com/', 'http', 'example.com', 80, false],
            'no path' => ['https://example.com', 'https', 'example.com', 443, false],
            'a query' => ['https://example.com/?a=b&c=d', 'https', 'example.com', 443, false],
            'an escaped path' => ['https://example.com/a%20b/%e2%82%ac', 'https', 'example.com', 443, false],
            'an @ after the host' => ['https://example.com/@evil.test', 'https', 'example.com', 443, false],
            'an @ in the query' => ['https://example.com/?u=a@b', 'https', 'example.com', 443, false],
            'one trailing dot is the same name' => ['https://example.com./', 'https', 'example.com', 443, false],
            'an underscore' => ['https://my_host.example.com/', 'https', 'my_host.example.com', 443, false],
            'an IPv4 address' => ['https://93.184.216.34/', 'https', '93.184.216.34', 443, true],
            'an IPv4 address and a port' => ['https://93.184.216.34:8443/', 'https', '93.184.216.34', 8443, true],
            'an IPv6 address' => ['https://[2606:4700::1111]/', 'https', '2606:4700::1111', 443, true],
            'an IPv6 address in capitals' => ['https://[2606:4700::ABCD]:8443/', 'https', '2606:4700::abcd', 8443, true],
            'a mapped IPv6 address' => ['https://[::ffff:127.0.0.1]/', 'https', '::ffff:127.0.0.1', 443, true],
            'a name that starts like a number' => ['https://1password.example.com/', 'https', '1password.example.com', 443, false],
            'a number inside a name' => ['https://10.example.com/', 'https', '10.example.com', 443, false],
            'a 63 character label' => ['https://'.str_repeat('a', 63).'.example.com/', 'https', str_repeat('a', 63).'.example.com', 443, false],
        ];
    }

    #[DataProvider('accepted')]
    public function test_it_accepts_and_normalizes(string $url, string $scheme, string $host, int $port, bool $literal): void
    {
        $parsed = (new UrlPolicy)->parse($url);

        self::assertNotNull($parsed, $url);
        self::assertSame($scheme, $parsed->scheme);
        self::assertSame($host, $parsed->host);
        self::assertSame($port, $parsed->port);
        self::assertSame($literal, $parsed->isIpLiteral);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rejected(): array
    {
        $urls = [
            'an empty string' => '',
            'not a URL' => 'example',
            'no scheme' => '//example.com/',
            'no host' => 'https:///path',
            'a colon and no host' => 'https://:443/',
            'another scheme' => 'ftp://example.com/',
            'a local file' => 'file://localhost/etc/passwd',
            'gopher' => 'gopher://example.com:70/_x',
            'javascript' => 'javascript:alert(1)',
            'a scheme with a typo' => 'htps://example.com/',
            'a user name' => 'https://user@example.com/',
            'a password' => 'https://user:secret@example.com/',
            'only a colon in the user info' => 'https://:@example.com/',
            'a port as the user name' => 'https://example.com:443@evil.test/',
            'the host in the user name' => 'https://example.com@127.0.0.1/',
            'an encoded @' => 'https://example.com%40evil.test/',
            'a fragment' => 'https://example.com/#part',
            'an empty fragment' => 'https://example.com/#',
            'a fragment before the @' => 'https://example.com#@evil.test/',
            'a space' => 'https://exa mple.com/',
            'a space in the path' => 'https://example.com/a b',
            'a tab' => "https://example.com/\t",
            'a backslash' => 'https://example.com\\@internal/',
            'a backslash in the path' => 'https://example.com/a\\b',
            'a line break' => "https://example.com/\r\nHost: internal",
            'a null byte' => "https://example.com\0.evil.test/",
            'a raw non-ASCII path' => "https://example.com/caf\u{e9}",
            'an encoded host' => 'https://%6c%6fcalhost/',
            'a percent sign in the host' => 'https://exa%6dple.com/',
            'a trailing dot twice' => 'https://example.com../',
            'a leading dot' => 'https://.example.com/',
            'an empty label' => 'https://example..com/',
            'a label of 64 characters' => 'https://'.str_repeat('a', 64).'.example.com/',
            'a host of 254 characters' => 'https://'.str_repeat('a.', 127).'com/',
            'a dash at the start of a label' => 'https://-example.com/',
            'a dash at the end of a label' => 'https://example-.com/',
            'a symbol in the host' => 'https://exa$mple.com/',
            'a comma in the host' => 'https://a,b.example.com/',
            'a port of zero' => 'https://example.com:0/',
            'a port too high' => 'https://example.com:65536/',
            'a port with letters' => 'https://example.com:80a/',
            'a negative port' => 'https://example.com:-1/',
            // curl reads each of these as 127.0.0.1.
            'a decimal address' => 'https://2130706433/',
            'a shortened address' => 'https://127.1/',
            'a three part address' => 'https://127.0.1/',
            'a hexadecimal address' => 'https://0x7f000001/',
            'a hexadecimal part' => 'https://0x7f.0x1/',
            'a hexadecimal part and numbers' => 'https://0x7f.0.0.1/',
            'an octal address' => 'https://0177.0.0.01/',
            'an octal first part' => 'https://0177.0.0.1/',
            'a leading zero' => 'https://127.0.0.01/',
            'a number above 255' => 'https://256.1.1.1/',
            'five parts' => 'https://1.2.3.4.5/',
            'a name that ends in a number' => 'https://example.0/',
            'a name that ends in a hexadecimal number' => 'https://example.0x7f/',
            'an empty hexadecimal number' => 'https://example.0x/',
            'an IPv6 zone' => 'https://[fe80::1%25eth0]/',
            'a raw IPv6 zone' => 'https://[fe80::1%eth0]/',
            'brackets around a name' => 'https://[localhost]/',
            'brackets around an IPv4 address' => 'https://[127.0.0.1]/',
            'an unclosed bracket' => 'https://[::1/',
            'an IPv6 address without brackets' => 'https://::1/',
            'text after the brackets' => 'https://[::1]evil.test/',
            'an empty IPv6 literal' => 'https://[]/',
            'a bad IPv6 literal' => 'https://[::g]/',
            'a name that is longer than the limit' => 'https://example.com/'.str_repeat('a', 2100),
        ];

        return array_map(static fn (string $url): array => [$url], $urls);
    }

    #[DataProvider('rejected')]
    public function test_it_rejects_what_could_be_read_two_ways(string $url): void
    {
        self::assertNull((new UrlPolicy)->parse($url), $url);
    }

    /**
     * @return array<string, array{string, string}> url, the host as ASCII
     */
    public static function internationalized(): array
    {
        return [
            'an accented letter' => ["https://b\u{fc}cher.example/", 'xn--bcher-kva.example'],
            'in capitals' => ["https://B\u{dc}CHER.example/", 'xn--bcher-kva.example'],
            'a Chinese name' => ["https://\u{4f8b}\u{3048}.example/", 'xn--r8jz45g.example'],
            'a full width dot' => ["https://example\u{3002}com/", 'example.com'],
            'already punycode' => ['https://xn--bcher-kva.example/', 'xn--bcher-kva.example'],
            'sharp s, as in the current standard' => ["https://fa\u{df}.example/", 'xn--fa-hia.example'],
        ];
    }

    #[DataProvider('internationalized')]
    public function test_a_non_ascii_host_becomes_its_ascii_form(string $url, string $host): void
    {
        if (! extension_loaded('intl')) {
            self::markTestSkipped('The intl extension is not installed (a polyfill is not enough).');
        }

        self::assertSame($host, (new UrlPolicy)->parse($url)?->host);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badInternationalized(): array
    {
        $urls = [
            'a full width digit address' => "https://\u{ff11}\u{ff12}\u{ff17}.0.0.1/",
            'a full width loopback in brackets' => "https://[\u{ff1a}\u{ff1a}1]/",
            'an invalid label' => 'https://xn--.example/',
            'a bad punycode label' => 'https://xn--a-ecp.example/',
            'a label with a dash in positions three and four' => "https://ab--c\u{e9}.example/",
            'a right to left mix' => "https://a\u{5d0}1.example/",
            'a space that looks like a dot' => "https://example\u{2024}com/",
            'a zero width joiner' => "https://exa\u{200d}mple.com/",
            'a soft hyphen alone' => "https://\u{ad}.example/",
        ];

        return array_map(static fn (string $url): array => [$url], $urls);
    }

    #[DataProvider('badInternationalized')]
    public function test_a_confusing_non_ascii_host_is_rejected(string $url): void
    {
        if (! extension_loaded('intl')) {
            self::markTestSkipped('The intl extension is not installed (a polyfill is not enough).');
        }

        self::assertNull((new UrlPolicy)->parse($url));
    }

    public function test_the_default_follows_the_intl_extension_and_not_a_polyfill(): void
    {
        $policy = new UrlPolicy;

        // With intl, a plain accented host converts. Without it (even when a polyfill defines idn_to_ascii) it is refused.
        self::assertSame(
            extension_loaded('intl') ? 'xn--bcher-kva.example' : null,
            $policy->parse("https://b\u{fc}cher.example/")?->host,
        );
        // Never accepted unconverted, and never by the polyfill's rules.
        self::assertNull((new UrlPolicy(idnAvailable: false))->parse("https://exa\u{200d}mple.com/"));
    }

    public function test_without_the_intl_extension_a_non_ascii_host_is_rejected(): void
    {
        $policy = new UrlPolicy(idnAvailable: false);

        self::assertNull($policy->parse("https://b\u{fc}cher.example/"));
        // ASCII, including punycode that is already written out, still works.
        self::assertSame('xn--bcher-kva.example', $policy->parse('https://xn--bcher-kva.example/')?->host);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function localNames(): array
    {
        $hosts = ['localhost', 'LOCALHOST', 'localhost.', 'Localhost', 'app.localhost', 'a.b.localhost.'];

        return array_combine($hosts, array_map(static fn (string $h): array => [$h], $hosts));
    }

    #[DataProvider('localNames')]
    public function test_the_local_names_are_marked(string $host): void
    {
        $parsed = (new UrlPolicy)->parse("https://{$host}/");

        self::assertNotNull($parsed);
        self::assertTrue($parsed->isLocalName);
    }

    public function test_other_names_are_not_marked(): void
    {
        foreach (['example.com', 'notlocalhost.example', 'localhost.example.com', 'my-localhost.test'] as $host) {
            self::assertFalse((new UrlPolicy)->parse("https://{$host}/")?->isLocalName, $host);
        }
    }

    public function test_the_url_that_curl_must_be_given_has_the_normalized_host(): void
    {
        $parsed = (new UrlPolicy)->parse('HTTPS://API.Example.COM./Path?X=1');

        self::assertSame('https://api.example.com/Path?X=1', $parsed?->url);
        self::assertSame('https://[2606:4700::abcd]:8443/a', (new UrlPolicy)->parse('https://[2606:4700::ABCD]:8443/a')?->url);
        self::assertSame('https://example.com:8443/', (new UrlPolicy)->parse('https://example.com:8443')?->url);
    }

    public function test_it_has_no_opinion_about_which_scheme_or_port_is_allowed(): void
    {
        // That is the guard's decision, which depends on configuration.
        self::assertSame(22, (new UrlPolicy)->parse('https://example.com:22/')?->port);
        self::assertSame('http', (new UrlPolicy)->parse('http://example.com/')?->scheme);
    }
}
