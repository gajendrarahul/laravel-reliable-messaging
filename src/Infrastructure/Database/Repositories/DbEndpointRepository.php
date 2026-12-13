<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

use Gajendrarahul\ReliableMessaging\Contracts\EndpointRepository;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\Subscription;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointView;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\StoredSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidEndpointConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\UniqueConstraintViolationException;

final class DbEndpointRepository implements EndpointRepository
{
    use ReadsRows;

    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly TableNames $tables,
        private readonly SqlDialectFactory $dialects,
    ) {}

    public function insert(TenantContext $tenant, EndpointId $id, EndpointDefinition $endpoint, string $encryptedSecret): void
    {
        $connection = $this->connection($tenant);

        $this->refusingTakenName(fn () => $connection->table($this->tables->endpoints())->insert(
            ['id' => $id->value, 'tenant_id' => $tenant->tenantId, 'secret_encrypted' => $encryptedSecret]
            + $this->columns($endpoint),
        ));

        $connection->table($this->tables->circuitBreakers())->insert([
            'endpoint_id' => $id->value,
            'tenant_id' => $tenant->tenantId,
        ]);
    }

    public function signingSecret(TenantContext $tenant, EndpointId $id): ?StoredSecret
    {
        $now = $this->dialects->for($this->connection($tenant))->dbNow();

        // One read, so the versions and both secrets belong together. Whether the
        // overlap has ended is decided by the database clock, like every deadline.
        $row = $this->query($tenant)->where('id', $id->value)->selectRaw(
            "secret_encrypted, secret_version, CASE WHEN previous_secret_expires_at > {$now} THEN previous_secret_encrypted END AS previous_secret",
        )->first();

        if ($row === null) {
            return null;
        }

        $values = (array) $row;
        $ciphertext = $values['secret_encrypted'] ?? null;
        $version = $values['secret_version'] ?? null;
        $previous = $values['previous_secret'] ?? null;

        if (! is_string($ciphertext) || ! is_numeric($version) || ($previous !== null && ! is_string($previous))) {
            throw new \LogicException('The endpoint row has no readable secret.');
        }

        return new StoredSecret($ciphertext, (int) $version, $previous);
    }

    public function find(TenantContext $tenant, EndpointId $id): ?EndpointView
    {
        $row = $this->query($tenant)->where('id', $id->value)->first();

        return $row === null ? null : $this->view((array) $row);
    }

    public function lock(TenantContext $tenant, EndpointId $id): ?EndpointView
    {
        $row = $this->query($tenant)->where('id', $id->value)->lockForUpdate()->first();

        return $row === null ? null : $this->view((array) $row);
    }

    public function all(TenantContext $tenant, bool $includeArchived): array
    {
        $query = $this->query($tenant);

        if (! $includeArchived) {
            $query->whereNull('archived_at');
        }

        return array_values(array_map(
            fn (object $row): EndpointView => $this->view((array) $row),
            $query->orderBy('name')->get()->all(),
        ));
    }

    public function subscriptions(TenantContext $tenant): array
    {
        $rows = $this->query($tenant)
            ->whereNull('archived_at')
            ->get(['id', 'event_types', 'max_attempts', 'config_version'])
            ->all();

        return array_values(array_map(function (object $row): Subscription {
            $row = (array) $row;

            return new Subscription(
                new EndpointId($this->text($row, 'id')),
                $this->patterns($row),
                $this->nullableInteger($row, 'max_attempts'),
                $this->integer($row, 'config_version'),
            );
        }, $rows));
    }

    public function update(TenantContext $tenant, EndpointId $id, EndpointDefinition $endpoint): void
    {
        $now = $this->now($tenant);

        $this->refusingTakenName(fn () => $this->query($tenant)->where('id', $id->value)->update(
            $this->columns($endpoint) + [
                'config_version' => new Expression('config_version + 1'),
                'updated_at' => $now,
            ],
        ));
    }

    public function replaceSecret(TenantContext $tenant, EndpointId $id, string $encryptedSecret, int $overlapSeconds): void
    {
        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);
        $table = $connection->getTablePrefix().$this->tables->endpoints();
        $now = $dialect->dbNow();
        $expires = $dialect->addSeconds($now);

        // MySQL assigns left to right, so the old secret is copied before it is replaced.
        $connection->update(
            "UPDATE {$table} SET previous_secret_encrypted = secret_encrypted, previous_secret_expires_at = {$expires}, "
            ."secret_encrypted = ?, secret_version = secret_version + 1, config_version = config_version + 1, updated_at = {$now} "
            .'WHERE tenant_id = ? AND id = ?',
            [$overlapSeconds, $encryptedSecret, $tenant->tenantId, $id->value],
        );
    }

    public function archive(TenantContext $tenant, EndpointId $id): void
    {
        $now = $this->now($tenant);

        $this->query($tenant)->where('id', $id->value)->whereNull('archived_at')->update([
            'archived_at' => $now,
            'config_version' => new Expression('config_version + 1'),
            'updated_at' => $now,
        ]);
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function columns(EndpointDefinition $endpoint): array
    {
        return [
            'name' => $endpoint->name,
            'url' => $endpoint->url,
            'enabled' => $endpoint->enabled,
            'event_types' => json_encode(array_values($endpoint->eventTypes), JSON_THROW_ON_ERROR),
            'timeout_seconds' => $endpoint->timeoutSeconds,
            'connect_timeout_seconds' => $endpoint->connectTimeoutSeconds,
            'max_attempts' => $endpoint->maxAttempts,
            'allow_insecure_http' => $endpoint->allowInsecureHttp,
        ];
    }

    /**
     * @param  \Closure(): mixed  $write
     */
    private function refusingTakenName(\Closure $write): void
    {
        try {
            $write();
        } catch (UniqueConstraintViolationException) {
            throw InvalidEndpointConfiguration::field('name', 'another endpoint of this tenant already has this name.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function view(array $row): EndpointView
    {
        return new EndpointView(
            id: new EndpointId($this->text($row, 'id')),
            tenantId: $this->text($row, 'tenant_id'),
            name: $this->text($row, 'name'),
            url: $this->text($row, 'url'),
            enabled: $this->boolean($row, 'enabled'),
            eventTypes: $this->patterns($row),
            secretVersion: $this->integer($row, 'secret_version'),
            previousSecretExpiresAt: $this->nullableTime($row, 'previous_secret_expires_at'),
            timeoutSeconds: $this->nullableInteger($row, 'timeout_seconds'),
            connectTimeoutSeconds: $this->nullableInteger($row, 'connect_timeout_seconds'),
            maxAttempts: $this->nullableInteger($row, 'max_attempts'),
            allowInsecureHttp: $this->boolean($row, 'allow_insecure_http'),
            configVersion: $this->integer($row, 'config_version'),
            archivedAt: $this->nullableTime($row, 'archived_at'),
            createdAt: $this->time($row, 'created_at'),
            updatedAt: $this->time($row, 'updated_at'),
        );
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return list<string>
     */
    private function patterns(array $row): array
    {
        $patterns = json_decode($this->text($row, 'event_types'), true, 8, JSON_THROW_ON_ERROR);

        return is_array($patterns) ? array_values(array_filter($patterns, is_string(...))) : [];
    }

    private function query(TenantContext $tenant): Builder
    {
        return $this->connection($tenant)->table($this->tables->endpoints())
            ->useWritePdo()
            ->where('tenant_id', $tenant->tenantId);
    }

    /**
     * @return Expression<literal-string>
     */
    private function now(TenantContext $tenant): Expression
    {
        return new Expression($this->dialects->for($this->connection($tenant))->dbNow());
    }

    private function connection(TenantContext $tenant): Connection
    {
        $connection = $this->connections->connection($tenant->connectionName);

        if (! $connection instanceof Connection) {
            throw new \LogicException('LRM needs an Illuminate\\Database\\Connection.');
        }

        return $connection;
    }
}
