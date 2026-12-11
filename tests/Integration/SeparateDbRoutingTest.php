<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\TenantScope;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantManager;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use PHPUnit\Framework\Attributes\DataProvider;

final class SeparateDbRoutingTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_each_tenant_is_written_to_its_own_database(string $server): void
    {
        $central = $this->useServer($server);
        $central->getSchemaBuilder()->dropAllTables();
        config()->set('reliable-messaging.tenancy.mode', 'separate');
        config()->set('reliable-messaging.tenancy.resolvers', [
            'context' => SwitchingTenantResolver::class,
            'connection' => SwitchingTenantResolver::class,
            'manager' => SwitchingTenantManager::class,
        ]);
        config()->set('database.connections.tenant', TestServers::connection($server, 'lrm_tenant_a'));

        $scope = $this->application()->make(TenantScope::class);
        $runner = $this->application()->make(TransactionRunner::class);
        $connections = $this->application()->make(TenantConnectionResolver::class);
        $manager = $this->application()->make(TenantDatabaseManager::class);

        foreach ($manager->tenants() as $id) {
            $tenant = new TenantContext($id, $connections->connectionFor($id));

            $scope->run($tenant, function (): void {
                $this->database()->connection('tenant')->getSchemaBuilder()->dropAllTables();
                $this->migrate('tenant');
            });

            $scope->run($tenant, fn (TenantContext $t) => $runner->run($t, function () use ($id): void {
                $this->insertEndpoint($this->database()->connection('tenant'), ['tenant_id' => $id]);
            }));

            self::assertArrayNotHasKey('tenant', $this->database()->getConnections(), 'The connection is purged on leaving.');
        }

        foreach (['a', 'b'] as $id) {
            $direct = $this->defineConnection('check_'.$id, TestServers::connection($server, 'lrm_tenant_'.$id));
            self::assertSame([$id], $direct->table('webhook_endpoints')->pluck('tenant_id')->all());
        }

        self::assertFalse($central->getSchemaBuilder()->hasTable('webhook_endpoints'), 'The central database gets no LRM tables.');
    }
}
