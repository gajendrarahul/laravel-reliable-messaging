<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Security;

use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\SecretDecryptionFailed;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;

/** Encrypts with the application's key (APP_KEY). */
final class LaravelSecretCipher implements SecretCipher
{
    public function __construct(
        private readonly StringEncrypter $encrypter,
    ) {}

    public function encrypt(SigningSecret $secret): string
    {
        return $this->encrypter->encryptString($secret->reveal());
    }

    public function decrypt(string $ciphertext): SigningSecret
    {
        try {
            return new SigningSecret($this->encrypter->decryptString($ciphertext));
        } catch (DecryptException|InvalidSecret) {
            // Not chained: a trace could carry the plaintext or ciphertext.
            throw new SecretDecryptionFailed;
        }
    }
}
