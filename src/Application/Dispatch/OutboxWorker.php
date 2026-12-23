<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

use Gajendrarahul\ReliableMessaging\Application\Observability\BacklogCollector;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryPipeline;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;
use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantActivation;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionGuard;
use Gajendrarahul\ReliableMessaging\Contracts\WakeupNotifier;
use Gajendrarahul\ReliableMessaging\Contracts\WorkerDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Events\Worker\TenantSkipped;
use Gajendrarahul\ReliableMessaging\Events\Worker\WorkerStarted;
use Gajendrarahul\ReliableMessaging\Events\Worker\WorkerStopping;
use Psr\Log\LoggerInterface;

/**
 * The long-running outbound loop: recover, claim, deliver, sleep. Any number of
 * these can run at once; the database is all they share.
 *
 * In single and shared mode one claim serves every tenant. In separate mode the
 * worker visits each tenant's database in turn.
 */
final class OutboxWorker
{
    private const DIRECTION = 'outbound';

    private const MAX_BACKOFF_SECONDS = 30;

    public function __construct(
        private readonly TenancyMode $mode,
        /** The LRM connection; unused in separate mode. */
        private readonly string $connectionName,
        private readonly ClaimStrategyFactory $claims,
        private readonly WorkerDatabase $database,
        private readonly TransactionGuard $guard,
        private readonly TenantActivation $activation,
        private readonly TenantConnectionResolver $tenantConnections,
        private readonly TenantDatabaseManager $manager,
        private readonly LeaseRecovery $recovery,
        private readonly DeliveryPipeline $pipeline,
        private readonly DeliveryRepository $deliveries,
        private readonly WakeupNotifier $wakeup,
        private readonly EventPublisher $events,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly int $leaseSeconds,
        private readonly int $recoveryLimit,
        private readonly int $tenantBackoffSeconds,
        private readonly int $idleDisconnectSeconds,
        private readonly int $maxInternalErrors,
        private readonly BacklogCollector $backlog,
        private readonly int $backlogIntervalSeconds,
    ) {}

    /**
     * Runs until a stop condition is met.
     *
     * @param  (\Closure(string, ?string): void)|null  $onStart  receives the worker id and the server description
     * @param  (\Closure(DeliveryReport): void)|null  $onDelivery
     *
     * @throws UnsupportedDatabase when the database cannot be claimed from safely
     */
    public function run(WorkerOptions $options, StopSignal $stop, ?\Closure $onStart = null, ?\Closure $onDelivery = null): WorkerSummary
    {
        $separate = $this->mode === TenancyMode::Separate;
        $scope = new TenantContext(TenantContext::DEFAULT_TENANT, $this->connectionName);
        // Refuse an unsafe server before announcing anything.
        $server = $separate ? null : $this->check($scope);

        $run = new WorkerRun(
            WorkerIdentity::generate($options->name),
            $options,
            new StopConditions($options, $stop, $this->clock),
            $separate ? new TenantIterator(
                $this->manager,
                $this->clock,
                $this->tenantBackoffSeconds,
                $options->tenants,
                $options->excludeTenants,
                $options->shard,
                $options->shardCount,
            ) : null,
            $onDelivery,
        );

        $this->logger->info('messaging.worker.started', ['worker_id' => $run->workerId, 'server' => $server]);
        $this->events->publish(new WorkerStarted($this->clock->now(), $run->workerId, self::DIRECTION, $options->toArray()));

        if ($onStart !== null) {
            $onStart($run->workerId, $server);
        }

        $reason = 'error';

        try {
            $reason = $this->loop($run, $scope);
        } finally {
            $this->logger->info('messaging.worker.stopping', ['worker_id' => $run->workerId, 'reason' => $reason]);
            $this->events->publish(new WorkerStopping($this->clock->now(), $run->workerId, self::DIRECTION, $reason));
        }

        $this->logger->info('messaging.worker.stopped', ['worker_id' => $run->workerId, 'processed' => $run->processed]);

        return new WorkerSummary($run->workerId, $reason, $run->processed, $run->results);
    }

    /** An unreachable server is not refused here: the loop keeps trying to reach it. */
    private function check(TenantContext $scope): ?string
    {
        try {
            return $this->database->prepare($scope);
        } catch (\Throwable $e) {
            if (! $this->database->lostConnection($e)) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * @return string why the loop ended
     */
    private function loop(WorkerRun $run, TenantContext $scope): string
    {
        $options = $run->options;
        $sleep = new AdaptiveSleep($options->sleepMinMs, $options->sleepMaxMs);
        $idleSince = null;
        $failures = 0;

        while (true) {
            if (($reason = $run->conditions->reason($run->processed)) !== null) {
                return $reason;
            }

            try {
                $claimed = $this->cycle($run, $scope);
                $failures = 0;
            } catch (\Throwable $e) {
                if (! $this->database->lostConnection($e)) {
                    throw $e;
                }

                $failures++;
                $this->logger->error('messaging.worker.database_unreachable', [
                    'worker_id' => $run->workerId,
                    'exception' => $e::class,
                    'failures' => $failures,
                ]);

                if ($options->dbRetryLimit > 0 && $failures > $options->dbRetryLimit) {
                    return 'database_unreachable';
                }

                // 1, 2, 4 ... 30 seconds.
                $this->pause($run, min(self::MAX_BACKOFF_SECONDS, 2 ** min($failures - 1, 5)));
                $this->reconnect($scope);

                continue;
            }

            if ($this->tooManyErrors($run)) {
                return 'internal_errors';
            }

            if ($options->once) {
                return 'once';
            }

            if ($claimed > 0) {
                $sleep->reset();
                $idleSince = null;

                continue;
            }

            if ($options->stopWhenEmpty) {
                return 'empty';
            }

            if (($reason = $run->conditions->reason($run->processed)) !== null) {
                return $reason;
            }

            $idleSince ??= $this->clock->monotonicNanos();

            // Separate mode already closes connections between tenants.
            if ($run->tenants === null && $this->clock->monotonicNanos() - $idleSince >= $this->idleDisconnectSeconds * 1_000_000_000) {
                $this->database->disconnect($scope);
                $idleSince = $this->clock->monotonicNanos();
            }

            $woken = $this->wakeup->wait($options->tenants === [] ? null : $options->tenants, $sleep->next());

            if ($woken !== null) {
                $sleep->reset();
                $run->tenants?->prioritise($woken);
            }
        }
    }

    /**
     * One claim, or in separate mode one claim per tenant.
     *
     * @return int how many deliveries were claimed
     */
    private function cycle(WorkerRun $run, TenantContext $scope): int
    {
        if ($run->tenants === null) {
            $only = $run->options->tenants === [] ? null : $run->options->tenants;

            $claimed = $this->serve($run, $scope, $only, $run->options->excludeTenants);
            $this->collectBacklogIfDue($run, $scope, $only);

            return $claimed;
        }

        $claimed = 0;

        foreach ($run->tenants->round() as $tenantId) {
            if ($run->conditions->reason($run->processed) !== null || $this->tooManyErrors($run)) {
                break;
            }

            try {
                $tenant = new TenantContext($tenantId, $this->tenantConnections->connectionFor($tenantId));
                $claimed += $this->activation->run($tenant, fn (TenantContext $t): int => $this->serve($run, $t, null, []));
            } catch (\Throwable $e) {
                // One broken tenant must not stop the others.
                $run->tenants->markFailed($tenantId);
                $this->skipped($run, $tenantId, $e);
            }
        }

        return $claimed;
    }

    /**
     * @param  list<string>|null  $only
     * @param  list<string>  $exclude
     */
    private function serve(WorkerRun $run, TenantContext $scope, ?array $only, array $exclude): int
    {
        $this->guard->closeLeaked($scope, 'before_batch');
        $this->database->prepare($scope);
        $this->recoverIfDue($run, $scope, $only, $exclude);

        $size = $run->claimSize();

        if ($size === 0) {
            return 0;
        }

        $batch = $this->claims->for($scope)->claim(
            $scope,
            ClaimTarget::Deliveries,
            new ClaimRequest($size, $this->leaseSeconds, $run->workerId, $only, $exclude),
        );

        foreach ($batch->deliveries as $index => $delivery) {
            if ($run->conditions->interrupted() || $this->tooManyErrors($run)) {
                $this->release($scope, array_slice($batch->deliveries, $index));
                break;
            }

            $this->deliver($run, $scope, $delivery);
            $this->guard->closeLeaked($scope, 'delivery');
        }

        return count($batch->deliveries);
    }

    private function deliver(WorkerRun $run, TenantContext $scope, LeasedDelivery $delivery): void
    {
        $tenant = new TenantContext($delivery->tenantId, $scope->connectionName);
        $send = fn (TenantContext $t): DeliveryReport => $this->pipeline->process($t, $delivery, $run->workerId);

        // Separate mode has activated the tenant around the whole batch.
        if ($run->tenants !== null) {
            $run->record($send($tenant));

            return;
        }

        try {
            $report = $this->activation->run($tenant, $send);
        } catch (\Throwable $e) {
            if ($this->database->lostConnection($e)) {
                throw $e;
            }

            // The tenant could not be activated. Try its delivery again later.
            $this->skipped($run, $delivery->tenantId, $e);
            $this->guard->closeLeaked($tenant, TenantSkipped::class);
            $this->deliveries->release($tenant, $delivery->id, $delivery->lease, $this->tenantBackoffSeconds, DeferReason::TenantUnavailable);

            return;
        }

        $run->record($report);
    }

    /**
     * Gives back claimed deliveries that were not started, so another worker can
     * take them at once and no attempt is used.
     *
     * @param  list<LeasedDelivery>  $deliveries
     */
    private function release(TenantContext $scope, array $deliveries): void
    {
        foreach ($deliveries as $delivery) {
            $this->deliveries->release(new TenantContext($delivery->tenantId, $scope->connectionName), $delivery->id, $delivery->lease);
        }
    }

    /**
     * @param  list<string>|null  $only
     * @param  list<string>  $exclude
     */
    private function recoverIfDue(WorkerRun $run, TenantContext $scope, ?array $only, array $exclude): void
    {
        $interval = $run->options->recoveryIntervalSeconds;

        if ($interval === 0) {
            return;
        }

        $last = $run->recoveredAt[$scope->tenantId] ?? null;
        $now = $this->clock->monotonicNanos();

        if ($last !== null && $now - $last < $interval * 1_000_000_000) {
            return;
        }

        $this->recovery->recover($scope, new RecoveryRequest($this->recoveryLimit, $only, $exclude, $run->workerId));
        $run->recoveredAt[$scope->tenantId] = $now;
    }

    /**
     * The backlog gauges, at most once per interval. A worker of one database
     * sets them for that database; in separate mode `outbox:status --metrics`
     * does it, because a gauge from one tenant would replace another's.
     *
     * @param  list<string>|null  $only
     */
    private function collectBacklogIfDue(WorkerRun $run, TenantContext $scope, ?array $only): void
    {
        // 0: no metrics recorder is configured, so there is nobody to tell.
        // A worker that serves only some tenants would set totals for those, and two such workers would
        // overwrite each other's: the gauges are set by workers that serve every tenant, or by outbox:status --metrics.
        if ($this->backlogIntervalSeconds === 0 || $only !== null || $run->options->excludeTenants !== []) {
            return;
        }

        $now = $this->clock->monotonicNanos();

        if ($run->collectedAt !== null && $now - $run->collectedAt < $this->backlogIntervalSeconds * 1_000_000_000) {
            return;
        }

        $run->collectedAt = $now;

        try {
            $this->backlog->collect($scope, $only);
        } catch (\Throwable $e) {
            $this->logger->warning('messaging.metrics_failed', ['worker_id' => $run->workerId, 'exception' => $e::class]);
        }
    }

    /** Many internal errors in a row suggest a broken process; a restart may fix it. */
    private function tooManyErrors(WorkerRun $run): bool
    {
        return $run->consecutiveInternalErrors > $this->maxInternalErrors;
    }

    private function skipped(WorkerRun $run, string $tenantId, \Throwable $e): void
    {
        $this->logger->error('messaging.tenant.skipped', [
            'worker_id' => $run->workerId,
            'tenant_id' => $tenantId,
            'exception' => $e::class,
        ]);
        $this->events->publish(new TenantSkipped($tenantId, $this->clock->now(), $run->workerId, $e::class, $this->tenantBackoffSeconds));
    }

    /** Waits, but notices a stop request within a tenth of a second. */
    private function pause(WorkerRun $run, int $seconds): void
    {
        for ($i = 0; $i < $seconds * 10 && ! $run->conditions->interrupted(); $i++) {
            usleep(100_000);
        }
    }

    private function reconnect(TenantContext $scope): void
    {
        if ($this->mode === TenancyMode::Separate) {
            return;
        }

        try {
            $this->database->reconnect($scope);
        } catch (\Throwable $e) {
            // Still down; the next cycle reports it and backs off further.
            $this->logger->debug('messaging.worker.reconnect_failed', ['exception' => $e::class]);
        }
    }
}
