<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan\Fixture\Tenancy;

final class NotARepository
{
    public function find(string $id): string
    {
        return $id;
    }
}
