<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Support;

use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use Gajendrarahul\ReliableMessaging\Tests\TestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Ramsey\Uuid\Uuid;

/**
 * Harness for tests that need a real server. Each test starts from an empty,
 * freshly migrated database.
 */
abstract class IntegrationTestCase extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function engines(): array
    {
        return TestServers::cases();
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            foreach (array_keys($this->database()->getConnections()) as $name) {
                $this->database()->purge($name);
            }
        }

        parent::tearDown();
    }

    /** Points the "lrm" connection at a server and makes it the default. */
    protected function useServer(string $server): Connection
    {
        if ($server === '') {
            self::markTestSkipped('LRM_TEST_DATABASES is not set. Start docker-compose.test.yml and set it to run this test.');
        }

        $connection = $this->defineConnection('lrm', TestServers::connection($server));
        config()->set('database.default', 'lrm');

        return $connection;
    }

    protected function freshDatabase(string $server): Connection
    {
        $connection = $this->useServer($server);
        $connection->getSchemaBuilder()->dropAllTables();
        $this->migrate('lrm');

        return $connection;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function defineConnection(string $name, array $config): Connection
    {
        config()->set("database.connections.{$name}", $config);
        $this->database()->purge($name);

        return $this->database()->connection($name);
    }

    protected function database(): DatabaseManager
    {
        return $this->application()->make(DatabaseManager::class);
    }

    protected function migrate(string $connection, bool $withOptional = false): void
    {
        $this->runArtisan('migrate', $connection, $withOptional);
    }

    protected function rollback(string $connection, bool $withOptional = false): void
    {
        $this->runArtisan('migrate:rollback', $connection, $withOptional);
    }

    private function runArtisan(string $command, string $connection, bool $withOptional): void
    {
        $paths = [self::migrationDirectory('')];

        if ($withOptional) {
            $paths[] = self::migrationDirectory('optional/');
        }

        $kernel = $this->application()->make(Kernel::class);
        $exit = $kernel->call($command, ['--database' => $connection, '--path' => $paths, '--realpath' => true, '--force' => true]);

        self::assertSame(0, $exit, $kernel->output());
    }

    /** The published form of the stubs: the same files without ".stub". */
    protected static function migrationDirectory(string $subdirectory): string
    {
        $target = sys_get_temp_dir().'/lrm-migrations-'.getmypid().'/'.($subdirectory === '' ? 'main' : 'optional');

        if (! is_dir($target)) {
            mkdir($target, 0700, true);
        }

        foreach (glob(ReliableMessagingServiceProvider::migrationsPath().'/'.$subdirectory.'*.php.stub') ?: [] as $stub) {
            copy($stub, $target.'/'.basename($stub, '.stub'));
        }

        return $target;
    }

    /**
     * @param  array<string, mixed>  $values  override the defaults
     */
    protected function insertEndpoint(Connection $db, array $values = []): string
    {
        $id = Uuid::uuid7()->toString();

        return $this->insertRow($db, 'webhook_endpoints', $values + [
            'id' => $id,
            'tenant_id' => 'default',
            'name' => 'endpoint-'.$id,
            'url' => 'https://example.test/hook',
            'event_types' => '["*"]',
            'secret_encrypted' => 'ciphertext',
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function insertMessage(Connection $db, array $values = []): string
    {
        return $this->insertRow($db, 'outbox_messages', $values + [
            'id' => Uuid::uuid7()->toString(),
            'tenant_id' => 'default',
            'producer' => 'app',
            'event_type' => 'order.placed',
            'aggregate_type' => 'order',
            'aggregate_id' => '1',
            'payload' => '{}',
            'payload_hash' => str_repeat('a', 64),
            'payload_bytes' => 2,
            'correlation_id' => 'correlation',
            'occurred_at' => '2026-01-01 00:00:00',
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function insertDelivery(Connection $db, string $message, string $endpoint, array $values = []): string
    {
        return $this->insertRow($db, 'outbox_deliveries', $values + [
            'id' => Uuid::uuid7()->toString(),
            'tenant_id' => 'default',
            'message_id' => $message,
            'endpoint_id' => $endpoint,
            'max_attempts' => 12,
            'available_at' => '2026-01-01 00:00:00',
            'endpoint_config_version' => 1,
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function insertInboxMessage(Connection $db, array $values = []): string
    {
        $id = Uuid::uuid7()->toString();

        return $this->insertRow($db, 'inbox_messages', $values + [
            'id' => $id,
            'tenant_id' => 'default',
            'source' => 'stripe',
            'idempotency_key' => $id,
            'payload' => '{}',
            'payload_hash' => str_repeat('a', 64),
            'headers' => '{}',
            'verification_method' => 'standard_webhooks_v1',
            'max_attempts' => 12,
            'correlation_id' => 'correlation',
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function insertRow(Connection $db, string $table, array $values): string
    {
        $db->table($table)->insert($values);
        $id = $values['id'] ?? '';
        self::assertIsString($id);

        return $id;
    }

    /**
     * @param  callable(): mixed  $write
     */
    protected function assertRejected(callable $write, string $constraint): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            self::assertStringContainsString($constraint, $e->getMessage());

            return;
        }

        self::fail("Expected {$constraint} to reject the write.");
    }
}
