<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan\Fixture\Tenancy;

final class DbGoodRepository implements GoodRepository
{
    public function __construct(private readonly string $connection) {}

    public function find(TenantContext $tenant, string $id): ?string
    {
        return $this->connection.$this->helper($id);
    }

    private function helper(string $id): string
    {
        return $id;
    }
}
