<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\DbTransactionRunner;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\ConfigTenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\NullTenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\SingleTenantResolver;
use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use Gajendrarahul\ReliableMessaging\Tests\TestCase;
use Illuminate\Support\ServiceProvider;

final class ServiceProviderBootTest extends TestCase
{
    public function test_it_boots_on_a_supported_laravel_major(): void
    {
        $major = (int) explode('.', $this->application()->version())[0];

        self::assertContains($major, [12, 13], 'Laravel '.$this->application()->version());
        self::assertTrue($this->application()->providerIsLoaded(ReliableMessagingServiceProvider::class));
    }

    public function test_it_merges_the_package_config(): void
    {
        /** @var array<string, mixed> $shipped */
        $shipped = require ReliableMessagingServiceProvider::configPath();

        self::assertSame($shipped, config('reliable-messaging'));
        self::assertSame(12, config('reliable-messaging.retry.max_attempts'));
    }

    public function test_host_overrides_win_over_package_defaults(): void
    {
        config()->set('reliable-messaging.delivery.batch_size', 25);

        self::assertSame(25, config('reliable-messaging.delivery.batch_size'));
    }

    public function test_it_publishes_the_config_under_its_tag(): void
    {
        $paths = ServiceProvider::pathsToPublish(ReliableMessagingServiceProvider::class, ReliableMessagingServiceProvider::CONFIG_PUBLISH_TAG);

        self::assertSame(
            [ReliableMessagingServiceProvider::configPath() => $this->application()->configPath('reliable-messaging.php')],
            $paths,
        );
    }

    public function test_it_binds_the_single_tenant_defaults(): void
    {
        $app = $this->application();

        self::assertInstanceOf(SingleTenantResolver::class, $app->make(TenantContextResolver::class));
        self::assertInstanceOf(ConfigTenantConnectionResolver::class, $app->make(TenantConnectionResolver::class));
        self::assertInstanceOf(NullTenantDatabaseManager::class, $app->make(TenantDatabaseManager::class));
        self::assertInstanceOf(DbTransactionRunner::class, $app->make(TransactionRunner::class));

        $tenant = $app->make(TenantContextResolver::class)->current();
        self::assertSame('default', $tenant->tenantId);
        self::assertSame(config('database.default'), $tenant->connectionName);
    }

    public function test_the_configured_connection_is_used_when_set(): void
    {
        config()->set('reliable-messaging.database.connection', 'messaging');

        self::assertSame('messaging', $this->application()->make(TenantContextResolver::class)->current()->connectionName);
        self::assertSame('messaging', $this->application()->make(TenantConnectionResolver::class)->connectionFor('default'));
    }

    public function test_invalid_configuration_fails_when_a_service_is_first_used(): void
    {
        config()->set('reliable-messaging.tenancy.mode', 'shared');

        $this->expectException(InvalidConfiguration::class);

        $this->application()->make(TenantContextResolver::class);
    }

    public function test_it_publishes_the_migrations_without_the_stub_suffix(): void
    {
        $core = ServiceProvider::pathsToPublish(ReliableMessagingServiceProvider::class, ReliableMessagingServiceProvider::MIGRATIONS_PUBLISH_TAG);
        $optional = ServiceProvider::pathsToPublish(ReliableMessagingServiceProvider::class, ReliableMessagingServiceProvider::TENANT_INDEX_PUBLISH_TAG);

        self::assertCount(8, $core);
        self::assertCount(1, $optional);

        foreach ([...$core, ...$optional] as $target) {
            self::assertStringEndsWith('.php', $target);
        }
    }
}
