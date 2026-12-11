<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Infrastructure\Clock\SystemClock;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\DbServerInfoProvider;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\ServerInfoProvider;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\CurrentDatabaseName;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\DbTransactionRunner;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Gajendrarahul\ReliableMessaging\Infrastructure\Id\RamseyIdGenerator;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\ConfigTenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\ConnectionIdentityCheck;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\NullTenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\SingleTenantResolver;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\TenantScope;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Configuration is validated when a service is first resolved, so a broken
 * config does not stop unrelated requests or "vendor:publish".
 */
final class ReliableMessagingServiceProvider extends ServiceProvider
{
    public const CONFIG_KEY = 'reliable-messaging';

    public const CONFIG_PUBLISH_TAG = 'reliable-messaging-config';

    public const MIGRATIONS_PUBLISH_TAG = 'reliable-messaging-migrations';

    public const TENANT_INDEX_PUBLISH_TAG = 'reliable-messaging-tenant-claim-index';

    public function register(): void
    {
        $this->mergeConfigFrom(self::configPath(), self::CONFIG_KEY);

        $this->registerDatabase();
        $this->registerTenancy();
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes(
                [self::configPath() => $this->app->configPath(self::CONFIG_KEY.'.php')],
                self::CONFIG_PUBLISH_TAG,
            );

            // Published, never auto-loaded: the host chooses where the tables go.
            $this->publishes($this->migrations(''), self::MIGRATIONS_PUBLISH_TAG);
            $this->publishes($this->migrations('optional/'), self::TENANT_INDEX_PUBLISH_TAG);
        }
    }

    public static function configPath(): string
    {
        return dirname(__DIR__, 2).'/config/'.self::CONFIG_KEY.'.php';
    }

    public static function migrationsPath(): string
    {
        return dirname(__DIR__, 2).'/database/migrations';
    }

    /**
     * @return array<string, string> stub => destination
     */
    private function migrations(string $subdirectory): array
    {
        $paths = [];

        foreach (glob(self::migrationsPath().'/'.$subdirectory.'*.php.stub') ?: [] as $stub) {
            $paths[$stub] = $this->app->databasePath('migrations/'.basename($stub, '.stub'));
        }

        return $paths;
    }

    private function registerDatabase(): void
    {
        $this->app->bind(Settings::class, static function (Application $app): Settings {
            $config = $app->make(Repository::class)->get(self::CONFIG_KEY);

            return (new ConfigValidator)->validate(is_array($config) ? $config : []);
        });

        $this->app->bind(TableNames::class, static fn (Application $app): TableNames => new TableNames($app->make(Settings::class)->tablePrefix));
        $this->app->bind(ServerInfoProvider::class, DbServerInfoProvider::class);
        $this->app->singleton(IdGenerator::class, RamseyIdGenerator::class);
        $this->app->singleton(Clock::class, SystemClock::class);
        $this->app->bind(EventPublisher::class, LaravelEventPublisher::class);

        $this->app->bind(TransactionRunner::class, static function (Application $app): TransactionRunner {
            $settings = $app->make(Settings::class);

            return new DbTransactionRunner(
                $app->make(DatabaseManager::class),
                $app->make(SqlDialectFactory::class),
                $app->make(EventPublisher::class),
                $settings->pgsqlLockTimeout,
                $settings->pgsqlStatementTimeout,
            );
        });
    }

    private function registerTenancy(): void
    {
        // Scoped, so nothing carries over between Octane requests or queue jobs.
        $this->app->scoped(TenantContextResolver::class, function (Application $app): TenantContextResolver {
            $settings = $app->make(Settings::class);

            return $settings->contextResolver === null
                ? new SingleTenantResolver($app->make(DatabaseManager::class), $settings->connection)
                : $this->custom($app, $settings->contextResolver, TenantContextResolver::class);
        });

        $this->app->scoped(TenantConnectionResolver::class, function (Application $app): TenantConnectionResolver {
            $settings = $app->make(Settings::class);

            return $settings->connectionResolver === null
                ? new ConfigTenantConnectionResolver($app->make(DatabaseManager::class), $settings->connection)
                : $this->custom($app, $settings->connectionResolver, TenantConnectionResolver::class);
        });

        $this->app->scoped(TenantDatabaseManager::class, function (Application $app): TenantDatabaseManager {
            $settings = $app->make(Settings::class);

            return $settings->databaseManager === null
                ? new NullTenantDatabaseManager
                : $this->custom($app, $settings->databaseManager, TenantDatabaseManager::class);
        });

        $this->app->scoped(TenantScope::class, static function (Application $app): TenantScope {
            $settings = $app->make(Settings::class);
            $database = $app->make(DatabaseManager::class);
            $separate = $settings->tenancyMode === TenancyMode::Separate;

            return new TenantScope(
                $app->make(TenantDatabaseManager::class),
                $app->make(ConnectionIdentityCheck::class),
                $app->make(LoggerInterface::class),
                // Only separate mode has per-tenant connections to close.
                $separate ? static function (string $connection) use ($database): void {
                    $database->purge($connection);
                } : null,
                $settings->purgeOnDeactivate ? 0 : $settings->maxOpenTenantConnections,
            );
        });

        $this->app->bind(ConnectionIdentityCheck::class, static fn (Application $app): ConnectionIdentityCheck => new ConnectionIdentityCheck(
            $app->make(DatabaseManager::class),
            $app->make(CurrentDatabaseName::class),
            $app->make(LoggerInterface::class),
        ));
    }

    /**
     * @template T of object
     *
     * @param  class-string  $class
     * @param  class-string<T>  $contract
     * @return T
     */
    private function custom(Application $app, string $class, string $contract): object
    {
        $instance = $app->make($class);

        if (! $instance instanceof $contract) {
            throw new \LogicException(sprintf('%s does not implement %s.', $class, $contract));
        }

        return $instance;
    }
}
