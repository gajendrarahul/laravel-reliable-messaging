<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\SecretDecryptionFailed;

/**
 * @internal
 */
interface SecretCipher
{
    public function encrypt(SigningSecret $secret): string;

    /**
     * @throws SecretDecryptionFailed
     */
    public function decrypt(string $ciphertext): SigningSecret;
}
