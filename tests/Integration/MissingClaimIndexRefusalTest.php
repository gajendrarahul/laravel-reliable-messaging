<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\CapabilityDetector;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class MissingClaimIndexRefusalTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_a_dropped_claim_index_is_refused_by_name(string $server): void
    {
        $db = $this->freshDatabase($server);
        $db->statement($db->getDriverName() === 'pgsql'
            ? 'DROP INDEX ix_deliveries_claim'
            : 'DROP INDEX ix_deliveries_claim ON outbox_deliveries');

        $this->expectException(UnsupportedDatabase::class);
        $this->expectExceptionMessage('ix_deliveries_claim');

        $this->application()->make(CapabilityDetector::class)->detect($db);
    }

    #[DataProvider('engines')]
    public function test_an_unmigrated_database_is_refused(string $server): void
    {
        $db = $this->useServer($server);
        $db->getSchemaBuilder()->dropAllTables();

        $this->expectException(UnsupportedDatabase::class);
        $this->expectExceptionMessage('ix_inbox_claim');

        $this->application()->make(CapabilityDetector::class)->detect($db);
    }
}
