<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\SecretDecryptionFailed;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\LaravelSecretCipher;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\SecretGenerator;
use Illuminate\Encryption\Encrypter;
use PHPUnit\Framework\TestCase;

final class LaravelSecretCipherTest extends TestCase
{
    public function test_what_it_encrypts_it_can_decrypt(): void
    {
        $cipher = $this->cipher(str_repeat('k', 32));
        $secret = (new SecretGenerator)->generate();

        $encrypted = $cipher->encrypt($secret);

        self::assertStringNotContainsString($secret->reveal(), $encrypted);
        self::assertSame($secret->reveal(), $cipher->decrypt($encrypted)->reveal());
    }

    public function test_another_key_cannot_decrypt(): void
    {
        $encrypted = $this->cipher(str_repeat('k', 32))->encrypt((new SecretGenerator)->generate());

        $this->expectException(SecretDecryptionFailed::class);

        $this->cipher(str_repeat('x', 32))->decrypt($encrypted);
    }

    private function cipher(string $key): LaravelSecretCipher
    {
        return new LaravelSecretCipher(new Encrypter($key, 'AES-256-CBC'));
    }
}
