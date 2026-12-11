<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan\Fixture\Sql\Infrastructure\Database;

final class SqlInDatabaseLayer
{
    public function claim(): string
    {
        return 'SELECT id FROM outbox_deliveries FOR UPDATE SKIP LOCKED';
    }
}
