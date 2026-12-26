<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

/**
 * The servers from docker-compose.test.yml. LRM_TEST_DATABASES selects them
 * (comma-separated); database tests are skipped when it is unset.
 */
final class TestServers
{
    private const SERVERS = [
        'pgsql15' => ['driver' => 'pgsql', 'port' => 25415],
        'pgsql16' => ['driver' => 'pgsql', 'port' => 25416],
        'pgsql17' => ['driver' => 'pgsql', 'port' => 25417],
        'pgsql18' => ['driver' => 'pgsql', 'port' => 25418],
        'mysql84' => ['driver' => 'mysql', 'port' => 23084],
        'mysql9' => ['driver' => 'mysql', 'port' => 23090],
    ];

    /**
     * Data-provider cases. A single empty case (which skips) when nothing matches.
     *
     * @return array<string, array{string}>
     */
    public static function cases(?string $driver = null): array
    {
        $cases = [];

        foreach (explode(',', (string) getenv('LRM_TEST_DATABASES')) as $name) {
            $name = trim($name);

            if ($name !== '' && ($driver === null || str_starts_with($name, $driver))) {
                $cases[$name] = [$name];
            }
        }

        return $cases === [] ? ['none requested' => ['']] : $cases;
    }

    /**
     * @return array<string, mixed> a Laravel connection configuration
     */
    public static function connection(string $server, string $database = 'lrm_test', string $user = 'lrm', string $password = 'lrm'): array
    {
        $spec = self::SERVERS[$server] ?? throw new \InvalidArgumentException('Unknown test server: '.$server);

        $common = [
            'driver' => $spec['driver'],
            'host' => getenv('LRM_TEST_DB_HOST') ?: '127.0.0.1',
            'port' => $spec['port'],
            'database' => $database,
            'username' => $user,
            'password' => $password,
            'prefix' => '',
        ];

        return $spec['driver'] === 'pgsql'
            ? $common + ['charset' => 'utf8', 'search_path' => 'public', 'sslmode' => 'prefer']
            : $common + ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_0900_ai_ci', 'strict' => true];
    }
}
