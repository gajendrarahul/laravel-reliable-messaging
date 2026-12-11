<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan\Fixture\Tenancy;

final class DbBadRepository implements TenantAwareRepository
{
    public function count(): int
    {
        return 0;
    }

    public function find(string $tenant): ?string
    {
        return $tenant;
    }
}
