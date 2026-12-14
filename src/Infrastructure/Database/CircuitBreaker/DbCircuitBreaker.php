<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\CircuitBreaker;

use Gajendrarahul\ReliableMessaging\Contracts\CircuitBreaker;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitChange;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitDecision;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitSettings;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitSignal;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitSnapshot;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitState;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitTransitions;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\OutcomeCounting;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialect;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\ReadsRows;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Expression;

/**
 * The breaker row of each endpoint (docs/reliability/circuit-breaker.md).
 *
 * `CircuitTransitions` decides; this class reads the row and stores the answer.
 * Every time comes from the database clock. A healthy endpoint costs no breaker
 * query after the one read in `acquire`.
 */
final class DbCircuitBreaker implements CircuitBreaker
{
    use ReadsRows;

    /** When the race for the probe is lost and the winner is not visible yet. */
    private const LOST_RACE_WAIT_SECONDS = 5;

    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly TableNames $tables,
        private readonly SqlDialectFactory $dialects,
        private readonly CircuitSettings $settings,
        private readonly IdGenerator $ids,
    ) {}

    public function acquire(TenantContext $tenant, EndpointId $endpoint): CircuitDecision
    {
        if (! $this->settings->enabled) {
            return CircuitDecision::allow();
        }

        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);

        $read = $this->read($connection, $dialect, $tenant, $endpoint, false);

        if ($read === null) {
            // A breaker row is made with its endpoint. A missing one is repaired, not an error.
            $this->createRow($connection, $dialect, $tenant, $endpoint);

            return CircuitDecision::allow();
        }

        [$row, $now] = $read;
        $answer = CircuitTransitions::acquire($row, $now, $this->settings, $this->ids->uuid4());

        if (! $answer->wonProbe()) {
            return $answer->decision;
        }

        // The same condition as the pure rule, now atomically. Only one caller can win.
        $table = $connection->getTablePrefix().$this->tables->circuitBreakers();
        $dbNow = $dialect->clockNow();
        $won = $connection->update(
            "UPDATE {$table} SET state = 'half_open', probe_token = ?, probe_expires_at = {$dialect->addSeconds($dbNow)}, updated_at = {$dbNow}"
                .' WHERE endpoint_id = ? AND tenant_id = ?'
                ." AND ((state = 'open' AND next_probe_at <= {$dbNow}) OR (state = 'half_open' AND probe_expires_at < {$dbNow}))",
            [$answer->decision->probeToken, $this->settings->probeLeaseSeconds, $endpoint->value, $tenant->tenantId],
        ) === 1;

        if ($won) {
            return $answer->decision;
        }

        return $this->afterLostRace($connection, $dialect, $tenant, $endpoint);
    }

    public function recordOutcome(TenantContext $tenant, EndpointId $endpoint, CircuitDecision $decision, AttemptOutcome $outcome, ?string $failureCode = null): ?CircuitChange
    {
        if (! $this->settings->enabled) {
            return null;
        }

        $signal = OutcomeCounting::signal($outcome, $failureCode);

        // Most deliveries end here, without touching the table.
        if ($decision->probeToken === null && ! $this->mayWrite($decision, $signal)) {
            return null;
        }

        $connection = $this->connection($tenant);
        $dialect = $this->dialects->for($connection);

        // The lock keeps two workers from both counting the failure that opens the circuit.
        $read = $this->read($connection, $dialect, $tenant, $endpoint, true);

        if ($read === null) {
            $this->createRow($connection, $dialect, $tenant, $endpoint);
            $read = $this->read($connection, $dialect, $tenant, $endpoint, true);
        }

        if ($read === null) {
            throw new \LogicException('The circuit breaker row could not be created.');
        }

        [$row, $now] = $read;
        $step = CircuitTransitions::record($row, $decision, $signal, $now, $this->settings);

        if (! $step->write) {
            return null;
        }

        $this->store($connection, $dialect, $tenant, $endpoint, $step->after);

        return $step->change;
    }

    /** Whether an allowed (not probing) delivery's outcome can change the row. */
    private function mayWrite(CircuitDecision $decision, CircuitSignal $signal): bool
    {
        return match ($signal) {
            CircuitSignal::Failure => true,
            // Only a success that ends a run of failures writes.
            CircuitSignal::Success => $decision->consecutiveFailures > 0,
            CircuitSignal::Reachable, CircuitSignal::Ignored => false,
        };
    }

    /** Somebody else took the probe between the read and the update. Look again, never wait. */
    private function afterLostRace(Connection $connection, SqlDialect $dialect, TenantContext $tenant, EndpointId $endpoint): CircuitDecision
    {
        $read = $this->read($connection, $dialect, $tenant, $endpoint, false);

        if ($read === null) {
            return CircuitDecision::defer(self::LOST_RACE_WAIT_SECONDS, DeferReason::ProbeInProgress);
        }

        [$row, $now] = $read;
        $again = CircuitTransitions::acquire($row, $now, $this->settings, '');

        // Still looks free: the other worker's probe came and went. Try again on the next pass.
        return $again->wonProbe()
            ? CircuitDecision::defer(self::LOST_RACE_WAIT_SECONDS, DeferReason::ProbeInProgress)
            : $again->decision;
    }

    /**
     * @return array{CircuitSnapshot, \DateTimeImmutable}|null the row and the database time of the read
     */
    private function read(Connection $connection, SqlDialect $dialect, TenantContext $tenant, EndpointId $endpoint, bool $lock): ?array
    {
        $table = $connection->getTablePrefix().$this->tables->circuitBreakers();
        $now = $dialect->clockNow();

        $rows = $connection->select(
            'SELECT state, consecutive_failures, consecutive_trips, opened_at, next_probe_at, probe_token, probe_expires_at,'
                ." last_failure_at, last_success_at, {$now} AS db_now FROM {$table} WHERE endpoint_id = ? AND tenant_id = ?"
                .($lock ? ' FOR UPDATE' : ''),
            [$endpoint->value, $tenant->tenantId],
            false,
        );

        if ($rows === []) {
            return null;
        }

        $values = (array) $rows[0];
        $state = CircuitState::tryFrom($this->text($values, 'state'))
            ?? throw new \UnexpectedValueException('The circuit breaker row has an unknown state.');

        return [new CircuitSnapshot(
            $state,
            $this->integer($values, 'consecutive_failures'),
            $this->integer($values, 'consecutive_trips'),
            $this->nullableTime($values, 'opened_at'),
            $this->nullableTime($values, 'next_probe_at'),
            $this->nullableText($values, 'probe_token'),
            $this->nullableTime($values, 'probe_expires_at'),
            $this->nullableTime($values, 'last_failure_at'),
            $this->nullableTime($values, 'last_success_at'),
        ), $this->time($values, 'db_now')];
    }

    private function store(Connection $connection, SqlDialect $dialect, TenantContext $tenant, EndpointId $endpoint, CircuitSnapshot $row): void
    {
        $connection->table($this->tables->circuitBreakers())
            ->where('endpoint_id', $endpoint->value)
            ->where('tenant_id', $tenant->tenantId)
            ->update([
                'state' => $row->state->value,
                'consecutive_failures' => $row->consecutiveFailures,
                'consecutive_trips' => $row->consecutiveTrips,
                'opened_at' => $this->timestamp($dialect, $row->openedAt),
                'next_probe_at' => $this->timestamp($dialect, $row->nextProbeAt),
                'probe_token' => $row->probeToken,
                'probe_expires_at' => $this->timestamp($dialect, $row->probeExpiresAt),
                'last_failure_at' => $this->timestamp($dialect, $row->lastFailureAt),
                'last_success_at' => $this->timestamp($dialect, $row->lastSuccessAt),
                'updated_at' => new Expression($dialect->clockNow()),
            ]);
    }

    private function timestamp(SqlDialect $dialect, ?\DateTimeImmutable $time): ?string
    {
        return $time === null ? null : $dialect->timestamp($time);
    }

    private function createRow(Connection $connection, SqlDialect $dialect, TenantContext $tenant, EndpointId $endpoint): void
    {
        $table = $connection->getTablePrefix().$this->tables->circuitBreakers();

        $connection->insert(
            $dialect->upsertIgnore($table, ['endpoint_id', 'tenant_id'], ['endpoint_id']),
            [$endpoint->value, $tenant->tenantId],
        );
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
