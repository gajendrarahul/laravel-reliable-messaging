<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantActivation;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Worker\TenantSkipped;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantManager;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * FI-11 (docs/testing/failure-injection.md): with a database per tenant, one tenant's database is
 * dropped while the worker is serving it. The worker skips that tenant and the others are unaffected.
 */
final class TenantDatabaseDroppedMidRunTest extends DispatchTestCase
{
    private const PER_TENANT = 12;

    #[DataProvider('engines')]
    public function test_fi11_a_tenant_whose_database_disappears_is_skipped_and_the_others_are_unaffected(string $server): void
    {
        $this->tenantDatabases($server, ['a', 'b']);
        $sent = 0;
        // The database of "a" goes away while its first batch is being sent.
        $this->transport->using(function () use (&$sent, $server): TransportResult {
            if (++$sent === 4) {
                $this->direct($server, 'a')->getSchemaBuilder()->dropAllTables();
            }

            return TransportResult::response(200);
        });

        $summary = $this->work(new WorkerOptions(batch: 5, memoryMb: 1024, stopWhenEmpty: true, recoveryIntervalSeconds: 0));

        // The worker did not crash, and the tenant it could still reach was served in full.
        self::assertSame('empty', $summary->reason);
        self::assertSame(array_fill(0, self::PER_TENANT, 'delivered'), $this->statuses($server, 'b'));
        $skipped = $this->published(TenantSkipped::class);
        self::assertNotSame([], $skipped, 'the tenant was reported as skipped');
        self::assertSame(['a'], array_values(array_unique(array_map(static fn (TenantSkipped $e): string => $e->tenantId, $skipped))));
        self::assertLessThanOrEqual(2, count($skipped), 'it backs off instead of trying again every cycle');
        self::assertContains('error messaging.tenant.skipped', $this->logger->lines);
    }

    /**
     * @param  list<string>  $tenants
     */
    private function tenantDatabases(string $server, array $tenants): void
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
        $manager = new SwitchingTenantManager($this->application()->make(Repository::class), $this->database());
        $this->application()->instance(TenantDatabaseManager::class, $manager);

        foreach ($tenants as $id) {
            $this->application()->make(TenantActivation::class)->run(new TenantContext($id, 'tenant'), function () use ($id): void {
                $db = $this->database()->connection('tenant');
                $db->getSchemaBuilder()->dropAllTables();
                $this->migrate('tenant');
                $this->pending($db, self::PER_TENANT, ['tenant_id' => $id]);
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
