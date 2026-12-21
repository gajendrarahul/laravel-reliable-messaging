<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Security;

/**
 * Step 1 of docs/security/ssrf-protection.md: reads a URL so strictly that two
 * parsers cannot disagree about where it points.
 *
 * It does not use parse_url(). It splits the URL itself, accepts only the shapes
 * it understands, and returns a rebuilt URL, so what is checked is exactly what is
 * requested. It rejects user info, fragments, backslashes, escapes in the host, every
 * spelling of an IPv4 address other than four plain decimal numbers (curl would read
 * "2130706433", "0x7f.1" and "0177.0.0.1" as 127.0.0.1), and any host name
 * that cannot be turned into plain ASCII.
 *
 * It does not decide whether the scheme or the port is allowed, which depends on
 * configuration. Pure.
 */
final class UrlPolicy
{
    private const MAX_LENGTH = 2048;

    private const IPV4 = '(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)';

    private readonly bool $idn;

    /**
     * @param  bool|null  $idnAvailable  whether international host names can be converted; null looks for the intl extension.
     *                                   It must be the extension itself: symfony/polyfill-intl-idn also defines idn_to_ascii(), and
     *                                   old versions of it accept hosts that intl refuses (OD-25), so a polyfill is not enough.
     */
    public function __construct(?bool $idnAvailable = null)
    {
        $this->idn = $idnAvailable ?? extension_loaded('intl');
    }

    public function parse(string $url): ?ParsedUrl
    {
        // No control characters, spaces, backslashes (read as "/" by some parsers) or fragments.
        if (strlen($url) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f\\\\#]/', $url) === 1) {
            return null;
        }

        // Only the host may hold anything but visible ASCII, and it is converted below.
        if (preg_match('#\A([A-Za-z][A-Za-z0-9+.-]*)://([^/?]*)([/?][\x21-\x7e]*)?\z#', $url, $match) !== 1) {
            return null;
        }

        $scheme = strtolower($match[1]);
        $authority = $match[2];
        $rest = $match[3] ?? '';

        if (($scheme !== 'https' && $scheme !== 'http') || str_contains($authority, '@')) {
            return null;
        }

        if (str_starts_with($authority, '[')) {
            if (preg_match('/\A\[([0-9A-Fa-f:.]+)\](?::(\d{1,5}))?\z/', $authority, $part) !== 1 || ! str_contains($part[1], ':')) {
                return null;
            }

            $binary = @inet_pton($part[1]);

            if ($binary === false) {
                return null;
            }

            $host = (string) inet_ntop($binary);
            $literal = true;
        } else {
            if (preg_match('/\A([^:]+)(?::(\d{1,5}))?\z/', $authority, $part) !== 1) {
                return null;
            }

            $host = $this->host($part[1]);

            if ($host === null) {
                return null;
            }

            $literal = preg_match('/\A'.self::IPV4.'\z/', $host) === 1;
        }

        $default = $scheme === 'https' ? 443 : 80;
        $port = ($part[2] ?? '') === '' ? $default : (int) $part[2];

        if ($port < 1 || $port > 65535) {
            return null;
        }

        return new ParsedUrl(
            $scheme,
            $host,
            $port,
            $literal,
            ! $literal && ($host === 'localhost' || str_ends_with($host, '.localhost')),
            $scheme.'://'.(str_contains($host, ':') ? "[{$host}]" : $host)
                .($port === $default ? '' : ":{$port}")
                .($rest === '' || $rest[0] === '?' ? '/'.$rest : $rest),
        );
    }

    /**
     * A host name or an IPv4 address as plain lower case ASCII, or null.
     */
    private function host(string $raw): ?string
    {
        $converted = false;

        if (preg_match('/\A[\x21-\x7e]+\z/', $raw) !== 1) {
            $raw = $this->idn ? $this->toAscii($raw) : null;
            $converted = true;
        } elseif ($this->idn && str_contains(strtolower($raw), 'xn--') && $this->toAscii($raw) === null) {
            // Punycode that does not decode is a sign of a made up name.
            return null;
        }

        if ($raw === null) {
            return null;
        }

        $host = strtolower($raw);

        // One trailing dot writes the same name ("localhost." is "localhost"); a second one is an empty label.
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        if ($host === '' || strlen($host) > 253) {
            return null;
        }

        $labels = explode('.', $host);

        foreach ($labels as $label) {
            if (preg_match('/\A[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\z/', $label) !== 1) {
                return null;
            }
        }

        if (preg_match('/\A'.self::IPV4.'\z/', $host) === 1) {
            // A name that only turns into digits after conversion is not what the user typed.
            return $converted ? null : $host;
        }

        // curl reads a name that ends in a number as an IPv4 address, written in decimal, octal or hexadecimal.
        return preg_match('/\A(?:\d+|0x[0-9a-f]*)\z/', end($labels)) === 1 ? null : $host;
    }

    private function toAscii(string $host): ?string
    {
        $result = idn_to_ascii(
            $host,
            IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_USE_STD3_RULES,
            INTL_IDNA_VARIANT_UTS46,
            $info,
        );

        return $result === false || $info['errors'] !== 0 ? null : $result;
    }
}
