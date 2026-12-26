<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Laravel\ConfigValidator;
use Gajendrarahul\ReliableMessaging\Laravel\ReliableMessagingServiceProvider;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantManager;
use Gajendrarahul\ReliableMessaging\Tests\Support\SwitchingTenantResolver;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigValidatorDatabaseTest extends TestCase
{
    public function test_the_shipped_defaults_are_valid(): void
    {
        $settings = (new ConfigValidator)->validate($this->defaults());

        self::assertSame(TenancyMode::Single, $settings->tenancyMode);
        self::assertSame(5, $settings->pgsqlLockTimeout);
        self::assertSame(30, $settings->pgsqlStatementTimeout);
    }

    public function test_separate_mode_with_all_three_resolvers_is_valid(): void
    {
        $config = $this->defaults();
        Arr::set($config, 'tenancy.mode', 'separate');
        Arr::set($config, 'tenancy.resolvers', [
            'context' => SwitchingTenantResolver::class,
            'connection' => SwitchingTenantResolver::class,
            'manager' => SwitchingTenantManager::class,
        ]);

        self::assertSame(TenancyMode::Separate, (new ConfigValidator)->validate($config)->tenancyMode);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}> changes, offending key
     */
    public static function invalid(): array
    {
        return [
            'a deferral limit no longer than the longest open circuit' => [['delivery.max_deferral_seconds' => 900], 'delivery.max_deferral_seconds'],
            'a deferral limit no longer than one wait for a disabled endpoint' => [[
                'delivery.max_deferral_seconds' => 3600, 'delivery.endpoint_disabled_defer_seconds' => 3600,
            ], 'delivery.max_deferral_seconds'],
            'a deferral limit over a year' => [['delivery.max_deferral_seconds' => 31536001], 'delivery.max_deferral_seconds'],
            'unknown mode' => [['tenancy.mode' => 'multi'], 'tenancy.mode'],
            'shared without a context resolver' => [['tenancy.mode' => 'shared'], 'tenancy.resolvers.context'],
            'separate without a manager' => [[
                'tenancy.mode' => 'separate',
                'tenancy.resolvers.context' => SwitchingTenantResolver::class,
                'tenancy.resolvers.connection' => SwitchingTenantResolver::class,
            ], 'tenancy.resolvers.manager'],
            'shared with per-tenant business data' => [[
                'tenancy.mode' => 'shared',
                'tenancy.resolvers.context' => SwitchingTenantResolver::class,
                'tenancy.business_connection_per_tenant' => true,
            ], 'tenancy.mode'],
            'resolver of the wrong type' => [['tenancy.resolvers.manager' => \stdClass::class], 'tenancy.resolvers.manager'],
            'resolver that does not exist' => [['tenancy.resolvers.context' => 'App\\Missing'], 'tenancy.resolvers.context'],
            'prefix with a quote' => [['database.table_prefix' => 'a"; DROP'], 'database.table_prefix'],
            'prefix too long' => [['database.table_prefix' => str_repeat('a', 21)], 'database.table_prefix'],
            'empty connection name' => [['database.connection' => ''], 'database.connection'],
            'zero lock timeout' => [['database.pgsql.lock_timeout' => 0], 'database.pgsql.lock_timeout'],
            'timeout as a string' => [['database.mysql.lock_wait_timeout' => '5'], 'database.mysql.lock_wait_timeout'],
            'boolean as a string' => [['tenancy.purge_on_deactivate' => 'yes'], 'tenancy.purge_on_deactivate'],
            'negative backoff' => [['tenancy.failed_tenant_backoff_seconds' => -1], 'tenancy.failed_tenant_backoff_seconds'],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('invalid')]
    public function test_an_invalid_value_is_rejected_by_key(array $changes, string $key): void
    {
        $config = $this->defaults();
        foreach ($changes as $path => $value) {
            Arr::set($config, $path, $value);
        }

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('"reliable-messaging.'.$key.'"');

        (new ConfigValidator)->validate($config);
    }

    public function test_a_deleted_nested_key_is_reported_by_name(): void
    {
        $config = $this->defaults();
        Arr::forget($config, 'database.pgsql.statement_timeout');

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('database.pgsql.statement_timeout');

        (new ConfigValidator)->validate($config);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function defaults(): array
    {
        $config = require ReliableMessagingServiceProvider::configPath();
        self::assertIsArray($config);

        return $config;
    }
}
