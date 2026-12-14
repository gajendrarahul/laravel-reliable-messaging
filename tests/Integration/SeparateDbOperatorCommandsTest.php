<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantActivation;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\RetentionTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantManager;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** Replaying and pruning with a database per tenant. */
final class SeparateDbOperatorCommandsTest extends RetentionTestCase
{
    #[DataProvider('engines')]
    public function test_replay_covers_every_tenant_database(string $server): void
    {
        $this->tenantDatabases($server);

        [$exit, $output] = $this->artisanCommand('outbox:retry-dead-letters', ['--all-tenants' => true, '--reason' => 'x', '--force' => true]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('2 replayed', $output);

        foreach (['a', 'b'] as $tenant) {
            self::assertSame(1, $this->direct($server, $tenant)->table('outbox_deliveries')->where('status', 'pending')->count());
            self::assertSame(1, $this->direct($server, $tenant)->table('messaging_audit_log')->count());
        }
    }

    #[DataProvider('engines')]
    public function test_one_tenant_can_be_chosen(string $server): void
    {
        $this->tenantDatabases($server);

        [$exit, $output] = $this->artisanCommand('outbox:prune', ['--tenant' => ['b']]);

        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->direct($server, 'a')->table('outbox_messages')->count());
        self::assertSame(1, $this->direct($server, 'b')->table('outbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_a_broken_tenant_is_reported_and_the_others_are_done(string $server): void
    {
        $this->tenantDatabases($server);
        $this->direct($server, 'a')->getSchemaBuilder()->dropAllTables();

        [$exit, $output] = $this->artisanCommand('outbox:prune', ['--all-tenants' => true]);

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('Tenant a could not be pruned', $output);
        self::assertSame(1, $this->direct($server, 'b')->table('outbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_health_that_checked_no_tenant_is_unknown_not_ok(string $server): void
    {
        $this->tenantDatabases($server);

        [$exit, $output] = $this->artisanCommand('messaging:health', ['--tenant' => ['acme-typo'], '--json' => true]);

        self::assertSame(3, $exit, $output);
        $report = json_decode($output, true);
        self::assertIsArray($report);
        self::assertSame(['acme-typo'], array_keys((array) $report['tenants']));
        self::assertStringContainsString('tenant.selected', $output);

        [$exit, $output] = $this->artisanCommand('messaging:health', ['--tenant' => ['b', 'acme-typo'], '--json' => true]);

        self::assertSame(3, $exit, 'one tenant that is not there is enough to say the probe could not tell');
        $report = json_decode($output, true);
        self::assertIsArray($report);
        self::assertSame(['acme-typo', 'b'], array_keys((array) $report['tenants']));
    }

    #[DataProvider('engines')]
    public function test_status_reads_every_tenant_database_and_reports_a_broken_one(string $server): void
    {
        $this->tenantDatabases($server);

        [$exit, $output] = $this->artisanCommand('outbox:status', ['--all-tenants' => true, '--json' => true, '--exact' => true]);

        self::assertSame(0, $exit, $output);
        $report = json_decode($output, true);
        self::assertIsArray($report);
        $tenants = (array) $report['tenants'];
        self::assertSame(['a', 'b'], array_keys($tenants));
        foreach ($tenants as $status) {
            self::assertIsArray($status);
            self::assertIsArray($status['dead_letters']);
            self::assertSame(1, $status['dead_letters']['count']);
        }

        [, $output] = $this->artisanCommand('outbox:status', ['--tenant' => ['b'], '--json' => true]);
        $report = json_decode($output, true);
        self::assertIsArray($report);
        self::assertSame(['b'], array_keys((array) $report['tenants']));

        $this->direct($server, 'a')->getSchemaBuilder()->dropAllTables();
        [$exit, $output] = $this->artisanCommand('outbox:status', ['--all-tenants' => true, '--json' => true]);

        self::assertSame(1, $exit, $output);
        $report = json_decode($output, true);
        self::assertIsArray($report);
        self::assertSame(['b'], array_keys((array) $report['tenants']));
        self::assertSame(['a'], array_keys((array) $report['failed']));
    }

    /** Two tenants, each with one old completed message and one dead letter. */
    private function tenantDatabases(string $server): void
    {
        $this->useServer($server);
        config()->set('reliable-messaging.tenancy.mode', 'separate');
        config()->set('reliable-messaging.tenancy.resolvers', [
            'context' => SwitchingTenantResolver::class,
            'connection' => SwitchingTenantResolver::class,
            'manager' => SwitchingTenantManager::class,
        ]);
        config()->set('database.connections.tenant', TestServers::connection($server, 'lrm_tenant_a'));
        $this->useFakes();
        $this->application()->instance(
            TenantDatabaseManager::class,
            new SwitchingTenantManager($this->application()->make(Repository::class), $this->database()),
        );

        foreach (['a', 'b'] as $id) {
            $this->application()->make(TenantActivation::class)->run(new TenantContext($id, 'tenant'), function () use ($id): void {
                $db = $this->database()->connection('tenant');
                $db->getSchemaBuilder()->dropAllTables();
                $this->migrate('tenant');
                $this->finished($db, message: ['tenant_id' => $id]);
                $this->deadLetter($db, null, ['tenant_id' => $id]);
            });
        }
    }

    private function direct(string $server, string $tenant): Connection
    {
        return $this->defineConnection('check_'.$tenant, TestServers::connection($server, 'lrm_tenant_'.$tenant));
    }
}
