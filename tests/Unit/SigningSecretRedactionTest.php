<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidSecret;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SigningSecretRedactionTest extends TestCase
{
    /** base64 of 32 "c" bytes: recognizable if it leaks. */
    private const SECRET = 'whsec_Y2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2M=';

    private const LEAK = 'Y2NjY2Nj';

    public function test_only_reveal_returns_the_value(): void
    {
        self::assertSame(self::SECRET, (new SigningSecret(self::SECRET))->reveal());
    }

    public function test_no_way_of_printing_it_shows_the_value(): void
    {
        $secret = new SigningSecret(self::SECRET);

        ob_start();
        var_dump($secret, [$secret]);
        $dumped = (string) ob_get_clean();

        $outputs = [
            'string' => (string) $secret,
            'var_dump' => $dumped,
            'print_r' => print_r($secret, true),
            'var_export' => var_export($secret, true),
            'json' => json_encode(['secret' => $secret], JSON_THROW_ON_ERROR),
            'array cast' => print_r((array) $secret, true),
        ];

        foreach ($outputs as $way => $output) {
            self::assertStringNotContainsString(self::LEAK, $output, $way);
        }

        self::assertSame('[redacted]', (string) $secret);
        self::assertSame('{"secret":"[redacted]"}', $outputs['json']);
    }

    public function test_it_cannot_be_serialized(): void
    {
        $this->expectException(\LogicException::class);

        serialize(new SigningSecret(self::SECRET));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalid(): array
    {
        return [
            'no prefix' => [base64_encode(str_repeat('c', 32))],
            'too short' => ['whsec_'.base64_encode(str_repeat('c', 23))],
            'too long' => ['whsec_'.base64_encode(str_repeat('c', 65))],
            'not base64' => ['whsec_'.str_repeat('!', 40)],
            'trailing newline' => [self::SECRET."\n"],
        ];
    }

    #[DataProvider('invalid')]
    public function test_a_malformed_secret_is_rejected_without_repeating_it(string $value): void
    {
        // Some PHP setups keep arguments in stack traces. Test with that on.
        $before = (string) ini_set('zend.exception_ignore_args', '0');

        try {
            new SigningSecret($value);
            self::fail('Expected InvalidSecret.');
        } catch (InvalidSecret $e) {
            self::assertStringNotContainsString(substr($value, 6, 12), $e->getMessage());
            // The first frame is the constructor call.
            self::assertInstanceOf(\SensitiveParameterValue::class, $e->getTrace()[0]['args'][0] ?? null);
        } finally {
            ini_set('zend.exception_ignore_args', $before);
        }
    }
}
