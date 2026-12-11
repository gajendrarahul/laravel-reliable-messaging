<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Infrastructure\Security\SecretGenerator;
use PHPUnit\Framework\TestCase;

final class SecretGeneratorTest extends TestCase
{
    public function test_it_generates_a_prefixed_32_byte_secret(): void
    {
        $secret = (new SecretGenerator)->generate()->reveal();

        self::assertStringStartsWith('whsec_', $secret);
        self::assertSame(32, strlen((string) base64_decode(substr($secret, 6), true)));
    }

    public function test_every_secret_is_different(): void
    {
        $generator = new SecretGenerator;

        self::assertNotSame($generator->generate()->reveal(), $generator->generate()->reveal());
    }
}
