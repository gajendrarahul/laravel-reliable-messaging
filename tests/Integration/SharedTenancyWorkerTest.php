<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Events\Worker\TenantSkipped;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTenantManager;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** All tenants in one database: one claim serves them, each delivery runs as its own tenant. */
final class SharedTenancyWorkerTest extends DispatchTestCase
{
    private RecordingTenantManager $manager;

    #[DataProvider('engines')]
    public function test_each_delivery_is_sent_with_its_tenant_active(string $server): void
    {
        $db = $this->sharedDatabase($server);
        $this->pending($db, 1, ['tenant_id' => 'a', 'available_at' => '2026-01-01 00:00:01']);
        $this->pending($db, 1, ['tenant_id' => 'b', 'available_at' => '2026-01-01 00:00:02']);
        $active = [];
        $this->transport->using(function () use (&$active): null {
            $active[] = $this->manager->calls[array_key_last($this->manager->calls) ?? 0] ?? null;

            return null;
        });

        $this->work();

        self::assertSame(['activate a', 'activate b'], $active);
        self::assertSame(['activate a', 'deactivate a', 'activate b', 'deactivate b'], $this->manager->calls);
        self::assertSame(2, $db->table('outbox_deliveries')->where('status', 'delivered')->count());
    }

    #[DataProvider('engines')]
    public function test_a_tenant_that_cannot_be_activated_is_deferred_without_using_an_attempt(string $server): void
    {
        $db = $this->sharedDatabase($server);
        [$id] = $this->pending($db, 1, ['tenant_id' => 'a']);
        $this->manager->failOnActivate = new \RuntimeException('no such tenant');

        $this->work();

        $row = $this->delivery($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertEquals(0, $row['attempt_count']);
        self::assertEquals(1, $row['deferral_count']);
        self::assertSame(60.0, round($this->seconds($row['available_at']) - $this->seconds($row['updated_at'])));
        self::assertSame('a', $this->published(TenantSkipped::class)[0]->tenantId);
        self::assertSame([], $this->transport->requests());
    }

    #[DataProvider('engines')]
    public function test_a_worker_can_be_pinned_to_tenants(string $server): void
    {
        $db = $this->sharedDatabase($server);
        [$a] = $this->pending($db, 1, ['tenant_id' => 'a']);
        [$b] = $this->pending($db, 1, ['tenant_id' => 'b']);

        $this->work(new WorkerOptions(memoryMb: 4096, stopWhenEmpty: true, excludeTenants: ['a']));

        self::assertSame('pending', $this->delivery($db, $a)['status']);
        self::assertSame('delivered', $this->delivery($db, $b)['status']);
    }

    private function sharedDatabase(string $server): Connection
    {
        config()->set('reliable-messaging.tenancy.mode', 'shared');
        config()->set('reliable-messaging.tenancy.resolvers.context', SwitchingTenantResolver::class);
        $db = $this->dispatchDatabase($server);
        $this->manager = new RecordingTenantManager;
        $this->application()->instance(TenantDatabaseManager::class, $this->manager);

        return $db;
    }
}
