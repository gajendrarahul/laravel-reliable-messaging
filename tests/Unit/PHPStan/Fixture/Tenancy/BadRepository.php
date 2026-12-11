<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan\Fixture\Tenancy;

interface BadRepository extends TenantAwareRepository
{
    public function find(string $id, TenantContext $tenant): ?string;
}
