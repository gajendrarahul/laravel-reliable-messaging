<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantActivation;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Events\Worker\TenantSkipped;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantManager;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** One worker serving a database per tenant. */
final class SeparateDbWorkerTest extends DispatchTestCase
{
    private SwitchingTenantManager $manager;

    #[DataProvider('engines')]
    public function test_it_visits_every_tenant_database(string $server): void
    {
        $this->tenantDatabases($server);

        $summary = $this->work();

        self::assertSame(['empty', 4], [$summary->reason, $summary->processed]);
        self::assertSame(['delivered', 'delivered'], $this->statuses($server, 'a'));
        self::assertSame(['delivered', 'delivered'], $this->statuses($server, 'b'));
        $activated = array_filter($this->manager->calls, static fn (string $call): bool => str_starts_with($call, 'activate '));
        self::assertCount(2 * count($activated), $this->manager->calls, 'Every activation is undone.');
    }

    #[DataProvider('engines')]
    public function test_a_broken_tenant_is_skipped_and_the_others_are_served(string $server): void
    {
        $this->tenantDatabases($server);
        // Tenant b now points at tenant a's database.
        $this->manager->misdirect = ['b' => 'lrm_tenant_a'];

        $this->work();

        self::assertSame(['delivered', 'delivered'], $this->statuses($server, 'a'));
        self::assertSame(['pending', 'pending'], $this->statuses($server, 'b'));
        $skipped = $this->published(TenantSkipped::class);
        self::assertCount(1, $skipped, 'It backs off instead of trying again every cycle.');
        self::assertSame('b', $skipped[0]->tenantId);
        self::assertContains('error messaging.tenant.skipped', $this->logger->lines);
    }

    #[DataProvider('engines')]
    public function test_a_tenant_without_the_tables_is_skipped(string $server): void
    {
        $this->tenantDatabases($server);
        $this->direct($server, 'a')->getSchemaBuilder()->dropAllTables();

        $this->work();

        self::assertSame(['delivered', 'delivered'], $this->statuses($server, 'b'));
        self::assertSame(['a'], array_map(static fn (TenantSkipped $e): string => $e->tenantId, $this->published(TenantSkipped::class)));
    }

    #[DataProvider('engines')]
    public function test_a_worker_can_be_limited_to_some_tenants(string $server): void
    {
        $this->tenantDatabases($server);

        $this->work(new WorkerOptions(memoryMb: 4096, stopWhenEmpty: true, tenants: ['b']));

        self::assertSame(['pending', 'pending'], $this->statuses($server, 'a'));
        self::assertSame(['delivered', 'delivered'], $this->statuses($server, 'b'));
    }

    #[DataProvider('engines')]
    public function test_the_worker_command_serves_every_tenant_database(string $server): void
    {
        $this->tenantDatabases($server);
        $kernel = $this->application()->make(Kernel::class);

        $exit = $kernel->call('outbox:work', ['--stop-when-empty' => true, '--memory' => '4096']);
        $output = $kernel->output();

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('one database per tenant, separate tenancy', $output);
        self::assertSame(['delivered', 'delivered'], $this->statuses($server, 'b'));
    }

    #[DataProvider('engines')]
    public function test_the_recovery_command_covers_every_tenant_database(string $server): void
    {
        $this->tenantDatabases($server);
        foreach (['a', 'b'] as $id) {
            $this->direct($server, $id)->table('outbox_deliveries')->update([
                'status' => 'in_flight',
                'lease_token' => '00000000-0000-4000-8000-000000000000',
                'lease_expires_at' => self::LONG_AGO,
                'claimed_at' => self::LONG_AGO,
                'leased_by' => 'dead-worker',
            ]);
        }

        $kernel = $this->application()->make(Kernel::class);
        $exit = $kernel->call('outbox:recover-expired', ['--all-tenants' => true]);

        self::assertSame(0, $exit, $kernel->output());
        self::assertSame(['pending', 'pending'], $this->statuses($server, 'a'));
        self::assertSame(['pending', 'pending'], $this->statuses($server, 'b'));
    }

    /** Two tenants, each with two pending deliveries in its own database. */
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
        $this->manager = new SwitchingTenantManager($this->application()->make(Repository::class), $this->database());
        $this->application()->instance(TenantDatabaseManager::class, $this->manager);

        foreach (['a', 'b'] as $id) {
            $this->application()->make(TenantActivation::class)->run(new TenantContext($id, 'tenant'), function () use ($id): void {
                $db = $this->database()->connection('tenant');
                $db->getSchemaBuilder()->dropAllTables();
                $this->migrate('tenant');
                $this->pending($db, 2, ['tenant_id' => $id]);
            });
        }
    }

    private function direct(string $server, string $tenant): Connection
    {
        return $this->defineConnection('check_'.$tenant, TestServers::connection($server, 'lrm_tenant_'.$tenant));
    }

    /**
     * @return list<mixed>
     */
    private function statuses(string $server, string $tenant): array
    {
        return array_values($this->direct($server, $tenant)->table('outbox_deliveries')->pluck('status')->all());
    }
}
