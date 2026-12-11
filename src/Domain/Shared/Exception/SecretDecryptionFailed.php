<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

final class SecretDecryptionFailed extends SecurityException
{
    public function __construct()
    {
        parent::__construct('A stored secret could not be decrypted. Check APP_KEY and APP_PREVIOUS_KEYS.');
    }
}
