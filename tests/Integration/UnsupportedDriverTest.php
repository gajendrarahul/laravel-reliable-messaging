<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\CapabilityDetector;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;

final class UnsupportedDriverTest extends IntegrationTestCase
{
    public function test_every_migration_refuses_sqlite(): void
    {
        $this->defineConnection('lite', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        config()->set('database.default', 'lite');

        $files = [...(glob(self::migrationDirectory('').'/*.php') ?: []), ...(glob(self::migrationDirectory('optional/').'/*.php') ?: [])];
        self::assertCount(9, $files);

        foreach ($files as $file) {
            $up = [require $file, 'up'];
            self::assertIsCallable($up);

            try {
                $up();
                self::fail(basename($file).' ran on SQLite.');
            } catch (UnsupportedDatabase $e) {
                self::assertStringContainsString('sqlite', $e->getMessage());
            }
        }
    }

    public function test_the_capability_check_and_dialects_refuse_sqlite(): void
    {
        $lite = $this->defineConnection('lite', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

        foreach ([
            fn () => $this->application()->make(CapabilityDetector::class)->detect($lite),
            fn () => (new SqlDialectFactory)->for($lite),
        ] as $call) {
            try {
                $call();
                self::fail('SQLite was accepted.');
            } catch (UnsupportedDatabase $e) {
                self::assertSame(3, UnsupportedDatabase::EXIT_CODE);
                self::assertStringContainsString('sqlite', $e->getMessage());
            }
        }
    }
}
