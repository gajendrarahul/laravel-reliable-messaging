<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

final class InvalidConfiguration extends ConfigurationException
{
    public static function forKey(string $key, string $reason): self
    {
        return new self(sprintf('Invalid configuration "reliable-messaging.%s": %s', $key, $reason));
    }
}
