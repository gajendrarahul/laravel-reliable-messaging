<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

/**
 * The database cannot run LRM safely. There is no fallback implementation
 * (ADR-004). Console commands exit with EXIT_CODE.
 */
final class UnsupportedDatabase extends ConfigurationException
{
    public const EXIT_CODE = 3;

    public static function driver(string $driver): self
    {
        return new self(sprintf('Unsupported database driver "%s". LRM supports "pgsql" and "mysql" only.', $driver));
    }

    public static function because(string $reason): self
    {
        return new self('Unsupported database: '.$reason);
    }
}
