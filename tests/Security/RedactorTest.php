<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Security;

use Gajendrarahul\ReliableMessaging\Domain\Security\RedactionRules;
use Gajendrarahul\ReliableMessaging\Domain\Security\Redactor;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RedactorTest extends TestCase
{
    /** Its base64 contains "/" and "+", which JSON and others treat specially. */
    private const KEY = "\xfb\xff\xbf0123456789abcdef012345678";

    private static function secret(): SigningSecret
    {
        return new SigningSecret('whsec_'.base64_encode(self::KEY));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function forms(): array
    {
        $whole = 'whsec_'.base64_encode(self::KEY);
        $encoded = base64_encode(self::KEY);

        return [
            'the secret' => [$whole],
            'without its prefix' => [$encoded],
            'without padding' => [rtrim($encoded, '=')],
            'url-safe base64' => [strtr(rtrim($encoded, '='), '+/', '-_')],
            'the key itself' => [self::KEY],
            'the key in hex' => [bin2hex(self::KEY)],
            'the key in capital hex' => [strtoupper(bin2hex(self::KEY))],
            'inside JSON' => [trim((string) json_encode($encoded), '"')],
        ];
    }

    #[DataProvider('forms')]
    public function test_the_secret_is_removed_in_any_form(string $form): void
    {
        $clean = (new Redactor)->redact("before {$form} after", 1000, [self::secret()]);

        self::assertStringNotContainsString($form, $clean);
        self::assertStringStartsWith('before ', $clean);
        self::assertStringEndsWith(' after', $clean);
        self::assertStringContainsString('[redacted:secret]', $clean);
    }

    public function test_the_signature_that_was_sent_is_removed(): void
    {
        $header = 'v1,'.base64_encode(str_repeat("\xff", 32));

        $clean = (new Redactor)->redact("got {$header} and ".substr($header, 3), 1000, signatures: [$header]);

        self::assertSame('got [redacted:signature] and [redacted:signature]', $clean);
    }

    public function test_things_that_look_like_credentials_are_removed_even_if_unknown(): void
    {
        $text = 'whsec_'.str_repeat('A', 32).' v1,'.str_repeat('B', 44).' Authorization: Bearer abc.def-123';

        self::assertSame(
            '[redacted:secret] [redacted:signature] Authorization: Bearer [redacted]',
            (new Redactor)->redact($text, 1000),
        );
    }

    public function test_control_characters_cannot_forge_a_log_line(): void
    {
        self::assertSame('a  [CRITICAL] b c d', (new Redactor)->redact("a\r\n[CRITICAL] b\0c\x1bd", 1000));
    }

    public function test_invalid_utf8_becomes_valid(): void
    {
        self::assertTrue(mb_check_encoding((new Redactor)->redact("a\xff\xfeb", 1000), 'UTF-8'));
    }

    public function test_it_is_cut_to_size_without_splitting_a_character(): void
    {
        $clean = (new Redactor)->redact(str_repeat('é', 100), 40);

        self::assertLessThanOrEqual(40, strlen($clean));
        self::assertStringEndsWith('…[truncated]', $clean);
        self::assertTrue(mb_check_encoding($clean, 'UTF-8'));
        self::assertSame('abc', (new Redactor)->redact('abcdef', 3));
    }

    /** An excerpt can end half-way through an echoed secret. */
    public function test_the_start_of_a_secret_left_at_the_cut_is_removed(): void
    {
        $half = substr(base64_encode(self::KEY), 0, 20);

        self::assertSame('error: ', (new Redactor)->redact("error: {$half}", 1000, [self::secret()], cut: true));
        self::assertSame("error: {$half}", (new Redactor)->redact("error: {$half}", 1000, [self::secret()]));
    }

    /**
     * @return array<string, array{string, string}> text, what must be gone
     */
    public static function assignments(): array
    {
        return [
            'api_key=' => ['failed: api_key=sk_live_abc123 end', 'sk_live_abc123'],
            'api-key:' => ['api-key: sk_live_abc123', 'sk_live_abc123'],
            'apikey in capitals' => ['APIKEY=sk_live_abc123', 'sk_live_abc123'],
            'token=' => ['callback?token=abcDEF123&x=1', 'abcDEF123'],
            'access_token=' => ['access_token=abcDEF123', 'abcDEF123'],
            'secret:' => ['client_secret: s3cr3t-value', 's3cr3t-value'],
            'password=' => ['password=hunter2', 'hunter2'],
            'spaces around' => ['password = hunter2', 'hunter2'],
            'JSON' => ['{"password":"hunter2","a":1}', 'hunter2'],
            'JSON with a space' => ['{"api_key": "sk_live_abc123"}', 'sk_live_abc123'],
            'single quotes' => ["token='abcDEF123'", 'abcDEF123'],
            'Basic credentials' => ['Authorization: Basic dXNlcjpwYXNzd29yZA==', 'dXNlcjpwYXNzd29yZA'],
            'user info in a URL' => ['connect to https://user:p4ss@internal.example/path failed', 'p4ss'],
            'only a user name in a URL' => ['https://tokenvalue123@internal.example/', 'tokenvalue123'],
            'user info in another scheme' => ['redis://:p4ss@10.0.0.1:6379', 'p4ss'],
        ];
    }

    #[DataProvider('assignments')]
    public function test_credentials_written_as_assignments_or_in_urls_are_removed(string $text, string $gone): void
    {
        $clean = (new Redactor)->redact($text, 1000);

        self::assertStringNotContainsString($gone, $clean);
        self::assertStringContainsString('[redacted', $clean);
    }

    public function test_text_without_credentials_is_not_changed(): void
    {
        foreach ([
            'connection refused to api.example.com:443',
            'HTTP 502 from https://api.example.com/hooks',
            'the tokenizer failed',
            'a secretary called',
            'passwords must be rotated',
            'cURL error 28: Operation timed out after 10001 milliseconds',
        ] as $text) {
            self::assertSame($text, (new Redactor)->redact($text, 1000), $text);
        }
    }

    public function test_the_value_after_a_known_name_is_removed_but_the_name_stays_readable(): void
    {
        self::assertSame('password=[redacted] and more', (new Redactor)->redact('password=hunter2 and more', 1000));
        self::assertSame('https://[redacted]@internal.example/x', (new Redactor)->redact('https://u:p@internal.example/x', 1000));
    }

    public function test_a_flood_of_assignments_is_cut_to_size_in_reasonable_time(): void
    {
        $started = microtime(true);
        $clean = (new Redactor)->redact(str_repeat('token=', 20000).str_repeat('a', 100000), 2048);

        self::assertLessThanOrEqual(2048, strlen($clean));
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sensitiveHeaders(): array
    {
        $names = ['Authorization', 'authorization', 'Proxy-Authorization', 'Cookie', 'Set-Cookie', 'X-Api-Key', 'X-Auth-Token', 'X-CSRF-Token', 'Webhook-Signature',
            'X-Hub-Signature-256', 'Stripe-Signature', 'X-Signature', 'X-Webhook-Secret', 'X-Amz-Security-Token', 'Private-Token', 'X-Secret-Key', 'X-Access-Key'];

        return array_combine($names, array_map(static fn (string $n): array => [$n], $names));
    }

    #[DataProvider('sensitiveHeaders')]
    public function test_sensitive_headers_are_recognized(string $name): void
    {
        self::assertTrue(RedactionRules::isSensitiveHeader($name));
    }

    public function test_other_headers_are_not_sensitive(): void
    {
        foreach (['Content-Type', 'User-Agent', 'X-Request-Id', 'Webhook-Id', 'Webhook-Timestamp', 'Retry-After', 'Content-Length', 'X-Forwarded-For', 'Keyboard-Layout'] as $name) {
            self::assertFalse(RedactionRules::isSensitiveHeader($name), $name);
        }
    }

    public function test_an_allowlist_never_lets_a_sensitive_header_through(): void
    {
        $kept = RedactionRules::allowedHeaders(
            ['Content-Type' => 'application/json', 'AUTHORIZATION' => 'Bearer x', 'x-api-key' => 'k', 'X-Custom' => 'v', 'Cookie' => 'a=b'],
            ['content-type', 'authorization', 'X-API-KEY', 'x-custom', 'cookie'],
        );

        self::assertSame(['content-type' => 'application/json', 'x-custom' => 'v'], $kept);
    }

    public function test_only_listed_headers_are_kept(): void
    {
        self::assertSame(['x-a' => '1'], RedactionRules::allowedHeaders(['X-A' => '1', 'X-B' => '2'], ['X-A']));
        self::assertSame([], RedactionRules::allowedHeaders(['X-A' => '1'], []));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function urls(): array
    {
        return [
            'path and query dropped' => ['https://api.example.com/hooks/SECRETPATH?token=abc', 'https://api.example.com'],
            'port kept' => ['https://api.example.com:8443/x', 'https://api.example.com:8443'],
            'user info dropped' => ['https://user:pass@api.example.com/x', 'https://api.example.com'],
            'IPv6 kept' => ['https://[2606:4700::1111]:8443/x', 'https://[2606:4700::1111]:8443'],
            'not a URL' => ['not a url with token=abc', '[invalid url]'],
            'empty' => ['', '[invalid url]'],
        ];
    }

    #[DataProvider('urls')]
    public function test_a_url_is_written_to_logs_as_scheme_host_and_port_only(string $url, string $expected): void
    {
        self::assertSame($expected, RedactionRules::urlForLog($url));
    }
}
