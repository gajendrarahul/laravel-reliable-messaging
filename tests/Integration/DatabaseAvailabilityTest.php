<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks that each test database server from docker-compose.test.yml is
 * reachable, runs the expected major version and has the test and tenant
 * databases.
 *
 * LRM_TEST_DATABASES lists the servers to check (comma-separated, for example
 * "pgsql18,mysql84"). A listed server that is unreachable FAILS the test.
 * With the variable unset the test is skipped, so a plain `composer test`
 * works without Docker. CI always sets it.
 */
final class DatabaseAvailabilityTest extends TestCase
{
    /** @var array<string, array{driver: string, port: int, major: string}> */
    private const SERVERS = [
        'pgsql15' => ['driver' => 'pgsql', 'port' => 25415, 'major' => '15'],
        'pgsql16' => ['driver' => 'pgsql', 'port' => 25416, 'major' => '16'],
        'pgsql17' => ['driver' => 'pgsql', 'port' => 25417, 'major' => '17'],
        'pgsql18' => ['driver' => 'pgsql', 'port' => 25418, 'major' => '18'],
        'mysql84' => ['driver' => 'mysql', 'port' => 23084, 'major' => '8.4'],
        'mysql9' => ['driver' => 'mysql', 'port' => 23090, 'major' => '9'],
    ];

    private const DATABASES = ['lrm_test', 'lrm_tenant_a', 'lrm_tenant_b'];

    /**
     * @return array<string, array{string}>
     */
    public static function servers(): array
    {
        $requested = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) getenv('LRM_TEST_DATABASES')),
        )));

        if ($requested === []) {
            return ['none requested' => ['']];
        }

        $cases = [];
        foreach ($requested as $server) {
            $cases[$server] = [$server];
        }

        return $cases;
    }

    #[DataProvider('servers')]
    public function test_server_is_reachable_with_test_and_tenant_databases(string $server): void
    {
        if ($server === '') {
            self::markTestSkipped('LRM_TEST_DATABASES is not set. Start docker-compose.test.yml and set it to run this test.');
        }

        self::assertArrayHasKey($server, self::SERVERS, 'Unknown server name in LRM_TEST_DATABASES: '.$server);
        $spec = self::SERVERS[$server];
        $host = getenv('LRM_TEST_DB_HOST') ?: '127.0.0.1';

        foreach (self::DATABASES as $database) {
            $dsn = sprintf('%s:host=%s;port=%d;dbname=%s', $spec['driver'], $host, $spec['port'], $database);
            $pdo = new PDO($dsn, 'lrm', 'lrm', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);

            $version = self::scalar($pdo, $spec['driver'] === 'pgsql' ? 'SHOW server_version' : 'SELECT VERSION()');
            self::assertIsString($version);
            self::assertStringStartsWith($spec['major'], $version, "$server/$database version");

            $current = self::scalar($pdo, $spec['driver'] === 'pgsql' ? 'SELECT current_database()' : 'SELECT DATABASE()');
            self::assertSame($database, $current);
        }
    }

    private static function scalar(PDO $pdo, string $sql): mixed
    {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement, $sql);

        return $statement->fetchColumn();
    }
}
