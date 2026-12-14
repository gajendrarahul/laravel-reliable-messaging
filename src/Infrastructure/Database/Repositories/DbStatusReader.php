<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories;

use Gajendrarahul\ReliableMessaging\Contracts\StatusReader;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitState;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryStatus;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxStatus;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Domain\Status\DatabaseStatus;
use Gajendrarahul\ReliableMessaging\Domain\Status\StatusRequest;
use Gajendrarahul\ReliableMessaging\Domain\Status\TenantStatus;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialect;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * Counts for `outbox:status`. Statuses that hold most of a big table (delivered,
 * cancelled, completed, processed) are only counted exactly when asked, and
 * MySQL estimates them from the server's own table statistics otherwise.
 */
final class DbStatusReader implements StatusReader
{
    use ReadsRows;

    /** How many endpoint names are listed for unhealthy circuits. */
    private const NAMES_LIMIT = 50;

    private const WORKING_DELIVERY = [DeliveryStatus::Pending, DeliveryStatus::InFlight, DeliveryStatus::DeadLettered];

    private const WORKING_MESSAGE = [MessageStatus::Pending, MessageStatus::DeadLettered];

    private const WORKING_INBOX = [InboxStatus::Pending, InboxStatus::Processing, InboxStatus::DeadLettered];

    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly TableNames $tables,
        private readonly SqlDialectFactory $dialects,
    ) {}

    public function read(TenantContext $scope, ?array $tenants, StatusRequest $request): DatabaseStatus
    {
        $connection = $this->connection($scope);
        $dialect = $this->dialects->for($connection);
        $estimate = ! $request->exact && $connection->getDriverName() === 'mysql';
        $endpoint = $request->endpoint === null ? null : $this->endpointId($connection, $scope, $tenants, $request->endpoint);

        $deliveryStatuses = $this->values($estimate ? self::WORKING_DELIVERY : DeliveryStatus::cases());
        $messageStatuses = $this->values($estimate ? self::WORKING_MESSAGE : MessageStatus::cases());
        $inboxStatuses = $this->values($estimate ? self::WORKING_INBOX : InboxStatus::cases());

        $deliveries = $this->grouped($this->deliveries($connection, $tenants, $endpoint), $deliveryStatuses);
        $oldestPending = $this->oldest($connection, $dialect, $tenants, $endpoint, 'available_at', true);
        $inboxOldest = $endpoint === null ? $this->oldestInbox($connection, $dialect, $tenants) : [];
        $oldestDead = $this->oldest($connection, $dialect, $tenants, $endpoint, 'dead_lettered_at', false, DeliveryStatus::DeadLettered);
        $deferred = $this->deferred($connection, $dialect, $tenants, $endpoint);
        $expired = $this->expired($connection, $dialect, $tenants, $endpoint);
        $circuits = $this->circuits($connection, $tenants, $endpoint);
        $unhealthy = $this->unhealthy($connection, $tenants, $endpoint);
        $messages = $endpoint === null ? $this->grouped($this->table($connection, $this->tables->messages(), $tenants), $messageStatuses) : [];
        $inbox = $endpoint === null ? $this->grouped($this->table($connection, $this->tables->inboxMessages(), $tenants), $inboxStatuses) : [];

        $statuses = [];
        $names = array_unique([...array_keys($deliveries), ...array_keys($circuits), ...array_keys($messages), ...array_keys($inbox)]);

        foreach ($names as $name) {
            $tenant = (string) $name;
            $counts = $deliveries[$tenant] ?? $this->zeros($deliveryStatuses);

            $statuses[$tenant] = new TenantStatus(
                $tenant,
                $counts,
                $oldestPending[$tenant] ?? null,
                $counts[DeliveryStatus::InFlight->value] ?? 0,
                $expired[$tenant] ?? 0,
                $counts[DeliveryStatus::DeadLettered->value] ?? 0,
                $oldestDead[$tenant] ?? null,
                $circuits[$tenant] ?? $this->zeros(array_column(CircuitState::cases(), 'value')),
                $unhealthy[$tenant] ?? [],
                ($deferred[$tenant] ?? [0, null])[0],
                ($deferred[$tenant] ?? [0, null])[1],
                $endpoint === null ? ($messages[$tenant] ?? $this->zeros($messageStatuses)) : null,
                $endpoint === null ? ($inbox[$tenant] ?? $this->zeros($inboxStatuses)) : null,
                $inboxOldest[$tenant] ?? null,
            );
        }

        return new DatabaseStatus($statuses, $estimate && $endpoint === null ? $this->estimates($connection) : null);
    }

    /**
     * Pending deliveries that were put off at least once. The count rides along with the age.
     *
     * @param  list<string>|null  $tenants
     * @return array<string, array{int, int}> tenant => count, age of the oldest
     */
    private function deferred(Connection $connection, SqlDialect $dialect, ?array $tenants, ?string $endpoint): array
    {
        $now = $dialect->clockNow();
        $rows = $this->deliveries($connection, $tenants, $endpoint)
            ->where('status', DeliveryStatus::Pending->value)
            ->where('deferral_count', '>', 0)
            ->groupBy('tenant_id')
            ->selectRaw("tenant_id, COUNT(*) AS n, MIN(created_at) AS oldest, {$now} AS db_now")
            ->get();
        $found = [];

        foreach ($rows as $row) {
            $values = (array) $row;
            $found[$this->text($values, 'tenant_id')] = [$this->integer($values, 'n'), $this->age($values, 'oldest')];
        }

        return $found;
    }

    /**
     * @param  list<string>|null  $tenants
     * @param  literal-string  $column
     * @return array<string, int> tenant => seconds
     */
    private function oldest(Connection $connection, SqlDialect $dialect, ?array $tenants, ?string $endpoint, string $column, bool $eligibleOnly, DeliveryStatus $status = DeliveryStatus::Pending): array
    {
        $now = $dialect->clockNow();
        $query = $this->deliveries($connection, $tenants, $endpoint)->where('status', $status->value);

        if ($eligibleOnly) {
            $query->whereRaw("available_at <= {$now}");
        }

        $found = [];

        foreach ($query->groupBy('tenant_id')->selectRaw("tenant_id, MIN({$column}) AS oldest, {$now} AS db_now")->get() as $row) {
            $values = (array) $row;

            // A row without the time (written by hand, say) must not stop the report.
            if (($values['oldest'] ?? null) === null) {
                continue;
            }

            $found[$this->text($values, 'tenant_id')] = $this->age($values, 'oldest');
        }

        return $found;
    }

    /**
     * @param  list<string>|null  $tenants
     * @return array<string, int> tenant => seconds the oldest eligible inbox message has waited
     */
    private function oldestInbox(Connection $connection, SqlDialect $dialect, ?array $tenants): array
    {
        $now = $dialect->clockNow();
        $found = [];
        $rows = $this->table($connection, $this->tables->inboxMessages(), $tenants)
            ->where('status', InboxStatus::Pending->value)
            ->whereRaw("available_at <= {$now}")
            ->groupBy('tenant_id')
            ->selectRaw("tenant_id, MIN(available_at) AS oldest, {$now} AS db_now")
            ->get();

        foreach ($rows as $row) {
            $values = (array) $row;
            $found[$this->text($values, 'tenant_id')] = $this->age($values, 'oldest');
        }

        return $found;
    }

    /**
     * @param  list<string>|null  $tenants
     * @return array<string, int> tenant => in-flight deliveries whose lease has run out
     */
    private function expired(Connection $connection, SqlDialect $dialect, ?array $tenants, ?string $endpoint): array
    {
        $now = $dialect->clockNow();
        $found = [];

        $rows = $this->deliveries($connection, $tenants, $endpoint)
            ->where('status', DeliveryStatus::InFlight->value)
            ->whereRaw("lease_expires_at < {$now}")
            ->groupBy('tenant_id')
            ->selectRaw('tenant_id, COUNT(*) AS n')
            ->get();

        foreach ($rows as $row) {
            $values = (array) $row;
            $found[$this->text($values, 'tenant_id')] = $this->integer($values, 'n');
        }

        return $found;
    }

    /**
     * @param  list<string>|null  $tenants
     * @return array<string, array<string, int>> tenant => endpoints by state
     */
    private function circuits(Connection $connection, ?array $tenants, ?string $endpoint): array
    {
        $found = [];
        $rows = $this->breakers($connection, $tenants, $endpoint)->groupBy('tenant_id', 'state')->selectRaw('tenant_id, state, COUNT(*) AS n')->get();

        foreach ($rows as $row) {
            $values = (array) $row;
            $tenant = $this->text($values, 'tenant_id');
            $found[$tenant] ??= $this->zeros(array_column(CircuitState::cases(), 'value'));
            $found[$tenant][$this->text($values, 'state')] = $this->integer($values, 'n');
        }

        return $found;
    }

    /**
     * @param  list<string>|null  $tenants
     * @return array<string, list<string>> tenant => endpoint names
     */
    private function unhealthy(Connection $connection, ?array $tenants, ?string $endpoint): array
    {
        $rows = $this->breakers($connection, $tenants, $endpoint)
            ->join($this->tables->endpoints().' as e', 'e.id', '=', $this->tables->circuitBreakers().'.endpoint_id')
            ->whereIn($this->tables->circuitBreakers().'.state', [CircuitState::Open->value, CircuitState::HalfOpen->value])
            ->orderBy('e.name')
            ->limit(self::NAMES_LIMIT * 100)
            ->get([$this->tables->circuitBreakers().'.tenant_id as tenant_id', 'e.name as name']);
        $found = [];

        foreach ($rows as $row) {
            $values = (array) $row;
            $tenant = $this->text($values, 'tenant_id');

            if (count($found[$tenant] ?? []) < self::NAMES_LIMIT) {
                $found[$tenant][] = $this->text($values, 'name');
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $statuses
     * @return array<string, array<string, int>> tenant => count by status
     */
    private function grouped(Builder $query, array $statuses): array
    {
        $found = [];

        foreach ($query->whereIn('status', $statuses)->groupBy('tenant_id', 'status')->selectRaw('tenant_id, status, COUNT(*) AS n')->get() as $row) {
            $values = (array) $row;
            $tenant = $this->text($values, 'tenant_id');
            $found[$tenant] ??= $this->zeros($statuses);
            $found[$tenant][$this->text($values, 'status')] = $this->integer($values, 'n');
        }

        return $found;
    }

    /**
     * What the server believes the finished rows come to, for the whole database.
     *
     * @return array<string, int>
     */
    private function estimates(Connection $connection): array
    {
        $found = [];
        $working = [
            'deliveries' => [$this->tables->deliveries(), self::WORKING_DELIVERY],
            'messages' => [$this->tables->messages(), self::WORKING_MESSAGE],
            'inbox' => [$this->tables->inboxMessages(), self::WORKING_INBOX],
        ];

        foreach ($working as $name => [$table, $statuses]) {
            $prefixed = $connection->getTablePrefix().$table;
            $row = $connection->selectOne('SELECT TABLE_ROWS AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$prefixed]);
            $rows = $row === null ? 0 : $this->integer((array) $row, 'n');
            $active = $connection->table($table)->whereIn('status', $this->values($statuses))->count();
            $found[$name] = max(0, $rows - $active);
        }

        return $found;
    }

    /**
     * @param  list<string>|null  $tenants
     */
    private function endpointId(Connection $connection, TenantContext $scope, ?array $tenants, string $endpoint): string
    {
        if ($tenants === null && $scope->tenantId === TenantContext::DEFAULT_TENANT) {
            $tenants = [TenantContext::DEFAULT_TENANT];
        }

        if ($tenants === null || count($tenants) !== 1) {
            throw new \InvalidArgumentException('Invalid option: --endpoint needs exactly one --tenant.');
        }

        $query = $connection->table($this->tables->endpoints())->where('tenant_id', $tenants[0]);
        $query = preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $endpoint) === 1
            ? $query->where('id', strtolower($endpoint))
            : $query->where('name', $endpoint);
        $row = $query->first(['id']);

        if ($row === null) {
            throw new \InvalidArgumentException("Invalid option: no endpoint \"{$endpoint}\" for tenant \"{$tenants[0]}\".");
        }

        return $this->text((array) $row, 'id');
    }

    /**
     * @param  list<string>|null  $tenants
     */
    private function deliveries(Connection $connection, ?array $tenants, ?string $endpoint): Builder
    {
        $query = $this->table($connection, $this->tables->deliveries(), $tenants);

        return $endpoint === null ? $query : $query->where('endpoint_id', $endpoint);
    }

    /**
     * @param  list<string>|null  $tenants
     */
    private function breakers(Connection $connection, ?array $tenants, ?string $endpoint): Builder
    {
        $query = $this->table($connection, $this->tables->circuitBreakers(), $tenants);

        return $endpoint === null ? $query : $query->where($this->tables->circuitBreakers().'.endpoint_id', $endpoint);
    }

    /**
     * @param  list<string>|null  $tenants
     */
    private function table(Connection $connection, string $table, ?array $tenants): Builder
    {
        $query = $connection->table($table);

        return $tenants === null ? $query : $query->whereIn($table.'.tenant_id', $tenants);
    }

    /**
     * Seconds from a stored time to the database time read with it.
     *
     * @param  array<array-key, mixed>  $values
     */
    private function age(array $values, string $column): int
    {
        return max(0, (int) round((float) $this->time($values, 'db_now')->format('U.u') - (float) $this->time($values, $column)->format('U.u')));
    }

    /**
     * @param  list<string>  $names
     * @return array<string, int>
     */
    private function zeros(array $names): array
    {
        return array_fill_keys($names, 0);
    }

    /**
     * @param  list<\BackedEnum>|array<array-key, \BackedEnum>  $cases
     * @return list<string>
     */
    private function values(array $cases): array
    {
        return array_values(array_map(static fn (\BackedEnum $case): string => (string) $case->value, $cases));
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
