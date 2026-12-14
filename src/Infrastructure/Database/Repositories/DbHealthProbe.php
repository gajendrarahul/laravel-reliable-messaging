<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitState;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryStatus;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxStatus;
use Gajendrarahul\ReliableMessaging\Domain\Observability\DatabaseFacts;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\MySqlCapabilities;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\PostgresCapabilities;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\ServerInfo;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\ServerInfoProvider;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;

/**
 * The queries behind `messaging:health` (docs/observability/health-checks.md).
 * Each reads an index, has a limit, and is stopped by the server after the
 * time it was given: a probe must stay cheap on a table of any size.
 */
final class DbHealthProbe implements HealthProbe
{
    use ReadsRows;

    /** How many pending rows, earliest due first, are looked at for deferrals. */
    private const DEFERRED_SCAN = 10_000;

    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly TableNames $tables,
        private readonly SqlDialectFactory $dialects,
        private readonly ServerInfoProvider $servers,
    ) {}

    public function ping(TenantContext $scope, int $timeoutSeconds): void
    {
        $connection = $this->connection($scope);
        $this->bounded($connection, $timeoutSeconds, static fn (string $hint): mixed => $connection->selectOne("SELECT {$hint}1 AS ok"));
    }

    public function facts(TenantContext $scope): DatabaseFacts
    {
        $connection = $this->connection($scope);
        $info = $this->servers->inspect($connection);
        $problem = null;
        $certified = false;
        $warnings = [];

        // Judged without the two facts that have checks of their own.
        $neutral = new ServerInfo($info->driver, $info->version, false, $info->binaryLogEnabled, $info->binlogFormat, $info->lockWaitTimeout, $info->defaultIsolation, []);

        try {
            $capabilities = $info->driver === 'pgsql' ? (new PostgresCapabilities)->evaluate($neutral) : (new MySqlCapabilities)->evaluate($neutral);
            $certified = $capabilities->certified;
            $warnings = $capabilities->warnings;
        } catch (UnsupportedDatabase $e) {
            $problem = $e->getMessage();
        }

        $schema = $connection->getSchemaBuilder();
        $missing = array_values(array_filter($this->tables->all(), static fn (string $table): bool => ! $schema->hasTable($table)));
        $dialect = $this->dialects->for($connection);
        $row = (array) $connection->selectOne("SELECT {$dialect->clockNow()} AS db_now");
        $skew = abs((float) (new \DateTimeImmutable)->format('U.u') - (float) $this->time($row, 'db_now')->format('U.u'));

        return new DatabaseFacts($info->driver, $info->version, $problem, $certified, $warnings, $info->readOnly, $missing, $info->missingClaimIndexes, $skew);
    }

    public function oldestPendingAge(TenantContext $scope, string $direction, ?array $tenants, int $timeoutSeconds): ?int
    {
        $connection = $this->connection($scope);
        $now = $this->dialects->for($connection)->clockNow();
        $table = $direction === self::INBOX ? $this->tables->inboxMessages() : $this->tables->deliveries();

        $row = $this->bounded($connection, $timeoutSeconds, fn (string $hint): mixed => $this->tenants($connection->table($table), $table, $tenants)
            ->where('status', 'pending')
            ->whereRaw("available_at <= {$now}")
            ->select(new Expression("{$hint}MIN(available_at) AS oldest, {$now} AS db_now"))
            ->first());
        $values = (array) $row;

        if ($row === null || ($values['oldest'] ?? null) === null) {
            return null;
        }

        return $this->age($values, 'oldest');
    }

    public function expiredLeases(TenantContext $scope, string $direction, ?array $tenants, int $graceSeconds, int $limit, int $timeoutSeconds): int
    {
        $connection = $this->connection($scope);
        $dialect = $this->dialects->for($connection);
        $table = $direction === self::INBOX ? $this->tables->inboxMessages() : $this->tables->deliveries();
        $status = $direction === self::INBOX ? InboxStatus::Processing->value : DeliveryStatus::InFlight->value;

        return $this->counted($connection, $timeoutSeconds, $limit, fn () => $this->tenants($connection->table($table), $table, $tenants)
            ->where('status', $status)
            ->whereRaw('lease_expires_at < '.$dialect->addSeconds($dialect->clockNow()), [-$graceSeconds])
            ->select('id'));
    }

    public function deadLetters(TenantContext $scope, string $direction, ?array $tenants, int $limit, int $timeoutSeconds): int
    {
        $connection = $this->connection($scope);
        $table = $direction === self::INBOX ? $this->tables->inboxMessages() : $this->tables->deliveries();

        return $this->counted($connection, $timeoutSeconds, $limit, fn () => $this->tenants($connection->table($table), $table, $tenants)
            ->where('status', 'dead_lettered')
            ->select('id'));
    }

    public function oldestDeferredAge(TenantContext $scope, ?array $tenants, int $timeoutSeconds): ?int
    {
        $connection = $this->connection($scope);
        $now = $this->dialects->for($connection)->clockNow();
        $table = $this->tables->deliveries();

        $row = $this->bounded($connection, $timeoutSeconds, function (string $hint) use ($connection, $table, $tenants, $now): mixed {
            $earliest = $this->tenants($connection->table($table), $table, $tenants)
                ->where('status', 'pending')
                ->orderBy('available_at')
                ->limit(self::DEFERRED_SCAN)
                ->select(['created_at', 'deferral_count']);

            return $connection->query()->fromSub($earliest, 'earliest')
                ->where('deferral_count', '>', 0)
                ->select(new Expression("{$hint}MIN(created_at) AS oldest, {$now} AS db_now"))
                ->first();
        });
        $values = (array) $row;

        if ($row === null || ($values['oldest'] ?? null) === null) {
            return null;
        }

        return $this->age($values, 'oldest');
    }

    public function openCircuits(TenantContext $scope, ?array $tenants, int $limit, int $timeoutSeconds): int
    {
        $connection = $this->connection($scope);
        $table = $this->tables->circuitBreakers();

        return $this->counted($connection, $timeoutSeconds, $limit, fn () => $this->tenants($connection->table($table), $table, $tenants)
            ->where('state', '<>', CircuitState::Closed->value)
            ->select('endpoint_id'));
    }

    public function sampleSecrets(TenantContext $scope, ?array $tenants, int $count, int $timeoutSeconds): array
    {
        $connection = $this->connection($scope);
        $table = $this->tables->endpoints();

        $rows = $this->bounded($connection, $timeoutSeconds, fn (string $hint): mixed => $this->tenants($connection->table($table), $table, $tenants)
            ->whereNull('archived_at')
            ->inRandomOrder()
            ->limit($count)
            ->select(new Expression("{$hint}secret_encrypted"))
            ->pluck('secret_encrypted'));
        $found = [];

        foreach (is_iterable($rows) ? $rows : [] as $secret) {
            if (is_string($secret)) {
                $found[] = $secret;
            }
        }

        return $found;
    }

    /**
     * Counts the rows of a query, stopping at $limit.
     *
     * @param  \Closure(): Builder  $rows
     */
    private function counted(Connection $connection, int $timeoutSeconds, int $limit, \Closure $rows): int
    {
        $row = $this->bounded($connection, $timeoutSeconds, fn (string $hint): mixed => $connection->query()
            ->fromSub($rows()->limit($limit), 'limited')
            ->select(new Expression("{$hint}COUNT(*) AS n"))
            ->first());

        return $this->integer((array) $row, 'n');
    }

    /**
     * @param  \Closure(literal-string): mixed  $query  gets the optimizer hint that bounds a MySQL SELECT, or ''
     */
    private function bounded(Connection $connection, int $timeoutSeconds, \Closure $query): mixed
    {
        $milliseconds = max(1, $timeoutSeconds) * 1000;

        if ($connection->getDriverName() === 'mysql') {
            // Made only of a fixed text and an integer.
            /** @var literal-string $hint */
            $hint = "/*+ MAX_EXECUTION_TIME({$milliseconds}) */ ";

            return $query($hint);
        }

        return $connection->transaction(function () use ($connection, $milliseconds, $query): mixed {
            $connection->statement("SET LOCAL statement_timeout = {$milliseconds}");

            return $query('');
        });
    }

    /**
     * @param  list<string>|null  $tenants
     */
    private function tenants(Builder $query, string $table, ?array $tenants): Builder
    {
        return $tenants === null ? $query : $query->whereIn($table.'.tenant_id', $tenants);
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private function age(array $values, string $column): int
    {
        return max(0, (int) round((float) $this->time($values, 'db_now')->format('U.u') - (float) $this->time($values, $column)->format('U.u')));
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
