<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan\Fixture\Tenancy;

interface GoodRepository extends TenantAwareRepository
{
    public function find(TenantContext $tenant, string $id): ?string;
}
