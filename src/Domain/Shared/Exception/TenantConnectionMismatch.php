<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

final class TenantConnectionMismatch extends TenancyException
{
    public static function between(string $tenantId, string $connection, string $expected, string $actual): self
    {
        return new self(sprintf(
            'Connection "%s" for tenant "%s" points at database "%s", expected "%s".',
            $connection,
            $tenantId,
            $actual,
            $expected,
        ));
    }
}
