<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit\PHPStan\Fixture\Sql\Application;

final class SqlInApplication
{
    public function claim(): string
    {
        return 'SELECT id FROM outbox_deliveries FOR UPDATE SKIP LOCKED';
    }

    public function upsert(string $table): string
    {
        return "INSERT INTO {$table} (id) VALUES (?) ON DUPLICATE KEY UPDATE id = id";
    }

    public function conflict(): string
    {
        return 'insert into t (id) values (1) on   conflict do nothing';
    }

    public function now(): string
    {
        return <<<'SQL'
            SELECT UTC_TIMESTAMP(6)
            SQL;
    }
}
