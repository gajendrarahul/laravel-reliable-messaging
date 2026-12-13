<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Security;

/**
 * What may be kept of things that came from outside or that carry credentials
 * (docs/security/secure-logging.md). Pure.
 */
final class RedactionRules
{
    /**
     * Shapes that are credentials whether or not LRM knows the secret, in the order they are applied.
     *
     * @var array<string, string> pattern => replacement
     */
    public const PATTERNS = [
        '/whsec_[A-Za-z0-9+\/=\\\\]{20,}/' => '[redacted:secret]',
        '/v1,[A-Za-z0-9+\/=\\\\]{40,}/' => '[redacted:signature]',
        '/Bearer\s+[^\s"\']+/i' => 'Bearer [redacted]',
        '/Authorization:\s*Basic\s+\S+/i' => 'Authorization: Basic [redacted]',
        // "token=abc", "api-key: abc", {"password":"abc"}: the value goes, the name stays readable.
        '/(api[_-]?key|token|secret|password|passwd)(["\']?\s*[=:]\s*)["\']?[^\s"\',;&})]+["\']?/i' => '$1$2[redacted]',
        // User info in a URL, in any scheme: https://user:pass@host, redis://:pass@host.
        '~([a-z][a-z0-9+.-]*://)[^\s/?#@]*@~i' => '$1[redacted]@',
    ];

    /** Names that are always credentials. */
    private const SENSITIVE_HEADERS = [
        'authorization', 'proxy-authorization', 'www-authenticate', 'proxy-authenticate', 'cookie', 'set-cookie', 'token', 'secret', 'apikey',
    ];

    /**
     * Whether a header may carry a credential: by its name, whatever its value is.
     */
    public static function isSensitiveHeader(string $name): bool
    {
        $name = strtolower(trim($name));

        return in_array($name, self::SENSITIVE_HEADERS, true)
            || str_contains($name, 'signature')
            || str_contains($name, 'api-key')
            || str_contains($name, 'apikey')
            || preg_match('/-(?:token|key|secret|password|passwd)\z/', $name) === 1;
    }

    /**
     * The headers that may be stored: those on the list, and never a sensitive one, even if listed.
     *
     * @param  array<string, string>  $headers
     * @param  list<string>  $allowlist
     * @return array<string, string> names in lower case
     */
    public static function allowedHeaders(array $headers, array $allowlist): array
    {
        $allowed = array_flip(array_map(strtolower(...), $allowlist));
        $kept = [];

        foreach ($headers as $name => $value) {
            $lower = strtolower((string) $name);

            if (isset($allowed[$lower]) && ! self::isSensitiveHeader($lower)) {
                $kept[$lower] = $value;
            }
        }

        return $kept;
    }

    /**
     * An endpoint URL as it may be logged: scheme, host and port. The path and the query
     * can hold tokens, and the user info is a credential.
     */
    public static function urlForLog(string $url): string
    {
        // Not UrlPolicy: a log line must also describe a URL that policy would refuse, minus its credentials.
        if (preg_match('~\A(https?)://(?:[^/?#@]*@)?(\[[0-9a-f:.]+\]|[a-z0-9._-]+)(?::(\d{1,5}))?(?:[/?#]|\z)~i', $url, $match) !== 1) {
            return '[invalid url]';
        }

        $scheme = strtolower($match[1]);
        $port = $match[3] ?? '';
        $default = $scheme === 'https' ? '443' : '80';

        return $scheme.'://'.strtolower($match[2]).($port === '' || $port === $default ? '' : ":{$port}");
    }
}
