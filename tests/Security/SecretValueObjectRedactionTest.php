<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Security;

use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecret;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecrets;
use PHPUnit\Framework\TestCase;

/** The inbound side of docs/security/secret-management.md rule 1 (the outbound one is in the unit suite). */
final class SecretValueObjectRedactionTest extends TestCase
{
    private const SECRET = 'whsec_Y2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2M=';

    private const LEAK = 'Y2NjY2Nj';

    public function test_only_reveal_returns_the_value(): void
    {
        self::assertSame(self::SECRET, (new InboundSecret(self::SECRET))->reveal());
    }

    public function test_no_way_of_printing_it_shows_the_value(): void
    {
        $secret = new InboundSecret(self::SECRET);
        $secrets = new InboundSecrets($secret);

        ob_start();
        var_dump($secret, [$secret], $secrets);
        $dumped = (string) ob_get_clean();

        foreach ([
            'string' => (string) $secret,
            'interpolated' => "secret={$secret}",
            'var_dump' => $dumped,
            'print_r' => print_r($secret, true).print_r($secrets, true),
            'var_export' => var_export($secret, true).var_export($secrets, true),
            'json' => json_encode(['secret' => $secret, 'all' => $secrets->all()], JSON_THROW_ON_ERROR),
            'array cast' => print_r((array) $secret, true).print_r((array) $secrets, true),
            'exception' => (new \RuntimeException("failed with {$secret}"))->getMessage(),
        ] as $way => $output) {
            self::assertStringNotContainsString(self::LEAK, $output, $way);
        }

        self::assertSame('[redacted]', (string) $secret);
    }

    public function test_it_cannot_be_serialized_or_cloned(): void
    {
        $secret = new InboundSecret(self::SECRET);

        try {
            serialize($secret);
            self::fail('serialize() worked.');
        } catch (\LogicException) {
            // expected
        }

        $this->expectException(\LogicException::class);

        self::assertNotSame($secret, clone $secret);
    }

    public function test_an_empty_secret_is_refused_without_repeating_it(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InboundSecret('');
    }

    public function test_a_trace_does_not_carry_the_value(): void
    {
        try {
            (static function (#[\SensitiveParameter] string $secret): never {
                throw new \RuntimeException('boom');
            })(self::SECRET);
        } catch (\RuntimeException $e) {
            self::assertStringNotContainsString(self::LEAK, $e->getTraceAsString());
        }
    }
}
