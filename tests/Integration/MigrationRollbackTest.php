<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\CapabilityDetector;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class MigrationRollbackTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_migrate_rollback_and_migrate_again_with_a_prefix_and_the_optional_index(string $server): void
    {
        $db = $this->useServer($server);
        config()->set('reliable-messaging.database.table_prefix', 'lrm_');
        $db->getSchemaBuilder()->dropAllTables();
        $tables = (new TableNames('lrm_'))->all();

        $this->migrate('lrm', withOptional: true);
        foreach ($tables as $table) {
            self::assertTrue($db->getSchemaBuilder()->hasTable($table), $table);
        }

        $this->rollback('lrm', withOptional: true);
        foreach ($tables as $table) {
            self::assertFalse($db->getSchemaBuilder()->hasTable($table), $table);
        }

        $this->migrate('lrm', withOptional: true);

        // The capability check finds the prefixed claim indexes.
        self::assertTrue($this->application()->make(CapabilityDetector::class)->detect($db)->certified);
    }
}
