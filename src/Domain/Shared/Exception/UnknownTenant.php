<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

final class UnknownTenant extends TenancyException
{
    public static function withId(string $tenantId): self
    {
        return new self(sprintf('Unknown tenant "%s".', $tenantId));
    }
}
