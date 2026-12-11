<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;

/**
 * Validates the database and tenancy sections. Later phases add theirs.
 *
 * Laravel merges published config only at the top level, so a deleted nested
 * key is reported by name and never silently defaulted.
 */
final class ConfigValidator
{
    /**
     * @param  array<array-key, mixed>  $config  the "reliable-messaging" array
     *
     * @throws InvalidConfiguration
     */
    public function validate(array $config): Settings
    {
        $connection = $this->value($config, 'database.connection');
        if ($connection !== null && (! is_string($connection) || $connection === '')) {
            throw InvalidConfiguration::forKey('database.connection', 'use a connection name or null.');
        }

        $prefix = $this->value($config, 'database.table_prefix');
        if (! is_string($prefix)) {
            throw InvalidConfiguration::forKey('database.table_prefix', 'must be a string.');
        }
        new TableNames($prefix);

        $modeValue = $this->value($config, 'tenancy.mode');
        $mode = is_string($modeValue) ? TenancyMode::tryFrom($modeValue) : null;
        if ($mode === null) {
            throw InvalidConfiguration::forKey('tenancy.mode', 'use "single", "shared" or "separate".');
        }

        $context = $this->implementation($config, 'tenancy.resolvers.context', TenantContextResolver::class);
        $resolver = $this->implementation($config, 'tenancy.resolvers.connection', TenantConnectionResolver::class);
        $manager = $this->implementation($config, 'tenancy.resolvers.manager', TenantDatabaseManager::class);

        $required = match ($mode) {
            TenancyMode::Single => [],
            TenancyMode::Shared => ['context' => $context],
            TenancyMode::Separate => ['context' => $context, 'connection' => $resolver, 'manager' => $manager],
        };

        foreach ($required as $name => $class) {
            if ($class === null) {
                throw InvalidConfiguration::forKey("tenancy.resolvers.{$name}", "required when tenancy.mode is \"{$mode->value}\".");
            }
        }

        if ($this->boolean($config, 'tenancy.business_connection_per_tenant') && $mode === TenancyMode::Shared) {
            throw InvalidConfiguration::forKey(
                'tenancy.mode',
                '"shared" cannot be atomic when business data lives in per-tenant databases. Use "separate".',
            );
        }

        return new Settings(
            connection: $connection,
            tablePrefix: $prefix,
            mysqlLockWaitTimeout: $this->integer($config, 'database.mysql.lock_wait_timeout', 1),
            pgsqlLockTimeout: $this->integer($config, 'database.pgsql.lock_timeout', 1),
            pgsqlStatementTimeout: $this->integer($config, 'database.pgsql.statement_timeout', 1),
            tenancyMode: $mode,
            contextResolver: $context,
            connectionResolver: $resolver,
            databaseManager: $manager,
            purgeOnDeactivate: $this->boolean($config, 'tenancy.purge_on_deactivate'),
            maxOpenTenantConnections: $this->integer($config, 'tenancy.max_open_tenant_connections', 1),
            failedTenantBackoffSeconds: $this->integer($config, 'tenancy.failed_tenant_backoff_seconds', 0),
        );
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function value(array $config, string $key): mixed
    {
        $value = $config;

        foreach (explode('.', $key) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                throw InvalidConfiguration::forKey($key, 'the key is missing. Compare your file with the package default.');
            }

            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function integer(array $config, string $key, int $minimum): int
    {
        $value = $this->value($config, $key);

        if (! is_int($value) || $value < $minimum) {
            throw InvalidConfiguration::forKey($key, "must be an integer of at least {$minimum}.");
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function boolean(array $config, string $key): bool
    {
        $value = $this->value($config, $key);

        if (! is_bool($value)) {
            throw InvalidConfiguration::forKey($key, 'must be true or false.');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @param  class-string  $contract
     * @return class-string|null
     */
    private function implementation(array $config, string $key, string $contract): ?string
    {
        $value = $this->value($config, $key);

        if ($value === null) {
            return null;
        }

        if (! is_string($value) || ! class_exists($value) || ! is_subclass_of($value, $contract)) {
            throw InvalidConfiguration::forKey($key, "must be the name of a class implementing {$contract}, or null.");
        }

        return $value;
    }
}
