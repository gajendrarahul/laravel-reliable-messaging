<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\CapabilityDetector;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use PHPUnit\Framework\Attributes\DataProvider;

/** Flips a global setting on the disposable test server and always restores it. */
final class ReadOnlyMySqlRefusalTest extends IntegrationTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function mysqlServers(): array
    {
        return TestServers::cases('mysql');
    }

    #[DataProvider('mysqlServers')]
    public function test_a_read_only_server_is_refused(string $server): void
    {
        $db = $this->freshDatabase($server);
        $root = $this->defineConnection('root', TestServers::connection($server, 'lrm_test', 'root', 'root'));

        try {
            $root->statement('SET GLOBAL super_read_only = ON');

            $this->expectException(UnsupportedDatabase::class);
            $this->expectExceptionMessage('read-only');

            $this->application()->make(CapabilityDetector::class)->detect($db);
        } finally {
            // super_read_only=ON also turned read_only on.
            $root->statement('SET GLOBAL super_read_only = OFF');
            $root->statement('SET GLOBAL read_only = OFF');
        }
    }
}
