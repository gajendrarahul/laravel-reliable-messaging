<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Security\BasicRedactor;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BasicRedactorTest extends TestCase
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
            'the key in hex' => [bin2hex(self::KEY)],
            'the key in capital hex' => [strtoupper(bin2hex(self::KEY))],
            'inside JSON' => [trim((string) json_encode($encoded), '"')],
        ];
    }

    #[DataProvider('forms')]
    public function test_the_secret_is_removed_in_any_form(string $form): void
    {
        $clean = (new BasicRedactor)->redact("before {$form} after", 1000, [self::secret()]);

        self::assertStringNotContainsString($form, $clean);
        self::assertStringStartsWith('before ', $clean);
        self::assertStringEndsWith(' after', $clean);
        self::assertStringContainsString('[redacted:secret]', $clean);
    }

    public function test_the_signature_that_was_sent_is_removed(): void
    {
        $header = 'v1,'.base64_encode(str_repeat("\xff", 32));

        $clean = (new BasicRedactor)->redact("got {$header} and ".substr($header, 3), 1000, signatures: [$header]);

        self::assertSame('got [redacted:signature] and [redacted:signature]', $clean);
    }

    public function test_things_that_look_like_credentials_are_removed_even_if_unknown(): void
    {
        $text = 'whsec_'.str_repeat('A', 32).' v1,'.str_repeat('B', 44).' Authorization: Bearer abc.def-123';

        self::assertSame(
            '[redacted:secret] [redacted:signature] Authorization: Bearer [redacted]',
            (new BasicRedactor)->redact($text, 1000),
        );
    }

    public function test_control_characters_cannot_forge_a_log_line(): void
    {
        self::assertSame('a  [CRITICAL] b c d', (new BasicRedactor)->redact("a\r\n[CRITICAL] b\0c\x1bd", 1000));
    }

    public function test_invalid_utf8_becomes_valid(): void
    {
        self::assertTrue(mb_check_encoding((new BasicRedactor)->redact("a\xff\xfeb", 1000), 'UTF-8'));
    }

    public function test_it_is_cut_to_size_without_splitting_a_character(): void
    {
        $clean = (new BasicRedactor)->redact(str_repeat('é', 100), 40);

        self::assertLessThanOrEqual(40, strlen($clean));
        self::assertStringEndsWith('…[truncated]', $clean);
        self::assertTrue(mb_check_encoding($clean, 'UTF-8'));
        self::assertSame('abc', (new BasicRedactor)->redact('abcdef', 3));
    }

    /** An excerpt can end half-way through an echoed secret. */
    public function test_the_start_of_a_secret_left_at_the_cut_is_removed(): void
    {
        $half = substr(base64_encode(self::KEY), 0, 20);

        self::assertSame('error: ', (new BasicRedactor)->redact("error: {$half}", 1000, [self::secret()], cut: true));
        self::assertSame("error: {$half}", (new BasicRedactor)->redact("error: {$half}", 1000, [self::secret()]));
    }
}
