<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\TenantConnectionMismatch;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\TenantScope;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantManager;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use PHPUnit\Framework\Attributes\DataProvider;

final class ConnectionIdentityMismatchTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_a_connection_pointing_at_another_tenant_never_runs_the_work(string $server): void
    {
        $this->useServer($server);
        config()->set('reliable-messaging.tenancy.mode', 'separate');
        config()->set('reliable-messaging.tenancy.resolvers', [
            'context' => SwitchingTenantResolver::class,
            'connection' => SwitchingTenantResolver::class,
            'manager' => SwitchingTenantManager::class,
        ]);
        config()->set('database.connections.tenant', TestServers::connection($server, 'lrm_tenant_a'));
        $manager = $this->application()->make(TenantDatabaseManager::class);
        self::assertInstanceOf(SwitchingTenantManager::class, $manager);
        $manager->misdirect = ['a' => 'lrm_tenant_b'];
        $ran = new \ArrayObject;

        try {
            $this->application()->make(TenantScope::class)->run(new TenantContext('a', 'tenant'), static function () use ($ran): void {
                $ran->append(true);
            });
            self::fail('The mismatch was not detected.');
        } catch (TenantConnectionMismatch $e) {
            self::assertStringContainsString('lrm_tenant_b', $e->getMessage());
        }

        self::assertCount(0, $ran);
        self::assertSame(['activate a', 'deactivate a'], $manager->calls);
    }
}
