<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Inbox;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\AdaptiveSleep;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopConditions;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopSignal;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\TenantIterator;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerIdentity;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerSummary;
use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\InboxRepository;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantActivation;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionGuard;
use Gajendrarahul\ReliableMessaging\Contracts\WorkerDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\LeasedInboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Events\Worker\TenantSkipped;
use Gajendrarahul\ReliableMessaging\Events\Worker\WorkerStarted;
use Gajendrarahul\ReliableMessaging\Events\Worker\WorkerStopping;
use Psr\Log\LoggerInterface;

/**
 * The long-running inbound loop: recover, claim, process, sleep. As with the outbox
 * worker, any number of these can run at once and the database is all they share.
 *
 * In single and shared mode one claim serves every tenant. In separate mode the worker
 * visits each tenant's database in turn.
 */
final class InboxWorker
{
    private const DIRECTION = 'inbound';

    private const MAX_BACKOFF_SECONDS = 30;

    public function __construct(
        private readonly TenancyMode $mode,
        /** The LRM connection; unused in separate mode. */
        private readonly string $connectionName,
        private readonly ClaimStrategyFactory $claims,
        /** Applies the inbox's own lock wait on MySQL, which host code in a processor inherits. */
        private readonly WorkerDatabase $database,
        private readonly TransactionGuard $guard,
        private readonly TenantActivation $activation,
        private readonly TenantConnectionResolver $tenantConnections,
        private readonly TenantDatabaseManager $manager,
        private readonly InboxLeaseRecovery $recovery,
        private readonly InboxProcessorRunner $runner,
        private readonly InboxRepository $inbox,
        private readonly EventPublisher $events,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly int $leaseSeconds,
        private readonly int $recoveryLimit,
        private readonly int $tenantBackoffSeconds,
        private readonly int $maxInternalErrors,
    ) {}

    /**
     * Runs until a stop condition is met.
     *
     * @param  (\Closure(string, ?string): void)|null  $onStart  receives the worker id and the server description
     * @param  (\Closure(InboxRunReport): void)|null  $onMessage
     */
    public function run(WorkerOptions $options, StopSignal $stop, ?\Closure $onStart = null, ?\Closure $onMessage = null): WorkerSummary
    {
        $separate = $this->mode === TenancyMode::Separate;
        $scope = new TenantContext(TenantContext::DEFAULT_TENANT, $this->connectionName);
        // Refuse an unsafe server before announcing anything.
        $server = $separate ? null : $this->check($scope);

        $run = new InboxWorkerRun(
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
            $onMessage,
        );

        $this->logger->info('messaging.inbox_worker.started', ['worker_id' => $run->workerId, 'server' => $server]);
        $this->events->publish(new WorkerStarted($this->clock->now(), $run->workerId, self::DIRECTION, $options->toArray()));

        if ($onStart !== null) {
            $onStart($run->workerId, $server);
        }

        $reason = 'error';

        try {
            $reason = $this->loop($run, $scope);
        } finally {
            $this->logger->info('messaging.inbox_worker.stopping', ['worker_id' => $run->workerId, 'reason' => $reason]);
            $this->events->publish(new WorkerStopping($this->clock->now(), $run->workerId, self::DIRECTION, $reason));
        }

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

    private function loop(InboxWorkerRun $run, TenantContext $scope): string
    {
        $options = $run->options;
        $sleep = new AdaptiveSleep($options->sleepMinMs, $options->sleepMaxMs);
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
                $this->logger->error('messaging.inbox_worker.database_unreachable', ['worker_id' => $run->workerId, 'exception' => $e::class, 'failures' => $failures]);

                if ($options->dbRetryLimit > 0 && $failures > $options->dbRetryLimit) {
                    return 'database_unreachable';
                }

                // 1, 2, 4 ... 30 seconds.
                $this->pause($run, min(self::MAX_BACKOFF_SECONDS, 2 ** min($failures - 1, 5)));
                $this->reconnect($scope);

                continue;
            }

            if ($run->consecutiveInternalErrors > $this->maxInternalErrors) {
                return 'internal_errors';
            }

            if ($options->once) {
                return 'once';
            }

            if ($claimed > 0) {
                $sleep->reset();

                continue;
            }

            if ($options->stopWhenEmpty) {
                return 'empty';
            }

            if (($reason = $run->conditions->reason($run->processed)) !== null) {
                return $reason;
            }

            $this->pause($run, 0, $sleep->next());
        }
    }

    /**
     * One claim, or in separate mode one claim per tenant.
     *
     * @return int how many messages were claimed
     */
    private function cycle(InboxWorkerRun $run, TenantContext $scope): int
    {
        if ($run->tenants === null) {
            $only = $run->options->tenants === [] ? null : $run->options->tenants;

            return $this->serve($run, $scope, $only, $run->options->excludeTenants);
        }

        $claimed = 0;

        foreach ($run->tenants->round() as $tenantId) {
            if ($run->conditions->reason($run->processed) !== null || $run->consecutiveInternalErrors > $this->maxInternalErrors) {
                break;
            }

            try {
                $tenant = new TenantContext($tenantId, $this->tenantConnections->connectionFor($tenantId));
                $claimed += $this->activation->run($tenant, fn (TenantContext $t): int => $this->serve($run, $t, null, []));
            } catch (\Throwable $e) {
                // One broken tenant must not stop the others.
                $run->tenants->markFailed($tenantId);
                $this->logger->error('messaging.tenant.skipped', ['worker_id' => $run->workerId, 'tenant_id' => $tenantId, 'exception' => $e::class]);
                $this->events->publish(new TenantSkipped($tenantId, $this->clock->now(), $run->workerId, $e::class, $this->tenantBackoffSeconds));
            }
        }

        return $claimed;
    }

    /**
     * @param  list<string>|null  $only
     * @param  list<string>  $exclude
     */
    private function serve(InboxWorkerRun $run, TenantContext $scope, ?array $only, array $exclude): int
    {
        $this->guard->closeLeaked($scope, 'before_batch');
        $this->database->prepare($scope);
        $this->recoverIfDue($run, $scope, $only, $exclude);

        $size = $run->claimSize();

        if ($size === 0) {
            return 0;
        }

        $batch = $this->claims->for($scope)->claimInbox($scope, new ClaimRequest($size, $this->leaseSeconds, $run->workerId, $only, $exclude, $run->options->sources === [] ? null : $run->options->sources));

        foreach ($batch->messages as $index => $message) {
            if ($run->conditions->interrupted() || $run->consecutiveInternalErrors > $this->maxInternalErrors) {
                $this->release($scope, array_slice($batch->messages, $index));
                break;
            }

            $this->process($run, $scope, $message);
            $this->guard->closeLeaked($scope, 'inbox_message');
        }

        return count($batch->messages);
    }

    private function process(InboxWorkerRun $run, TenantContext $scope, LeasedInboxMessage $message): void
    {
        $tenant = new TenantContext($message->tenantId, $scope->connectionName);
        $work = fn (TenantContext $t): InboxRunReport => $this->runner->process($t, $message, $run->workerId);

        // Separate mode has activated the tenant around the whole batch.
        if ($run->tenants !== null) {
            $run->record($work($tenant));

            return;
        }

        try {
            $report = $this->activation->run($tenant, $work);
        } catch (\Throwable $e) {
            if ($this->database->lostConnection($e)) {
                throw $e;
            }

            // The tenant could not be activated. Its message waits for the lease to expire.
            $this->logger->error('messaging.tenant.skipped', ['worker_id' => $run->workerId, 'tenant_id' => $message->tenantId, 'exception' => $e::class]);
            $this->inbox->release($tenant, $message->id, $message->lease);

            return;
        }

        $run->record($report);
    }

    /**
     * Gives back claimed messages that were not started, so another worker can take
     * them at once and no run is used.
     *
     * @param  list<LeasedInboxMessage>  $messages
     */
    private function release(TenantContext $scope, array $messages): void
    {
        foreach ($messages as $message) {
            $this->inbox->release(new TenantContext($message->tenantId, $scope->connectionName), $message->id, $message->lease);
        }
    }

    /**
     * @param  list<string>|null  $only
     * @param  list<string>  $exclude
     */
    private function recoverIfDue(InboxWorkerRun $run, TenantContext $scope, ?array $only, array $exclude): void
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

    /** Waits, but notices a stop request within a tenth of a second. */
    private function pause(InboxWorkerRun $run, int $seconds, ?int $milliseconds = null): void
    {
        $tenths = $milliseconds === null ? $seconds * 10 : (int) ceil($milliseconds / 100);

        for ($i = 0; $i < $tenths && ! $run->conditions->interrupted(); $i++) {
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
            $this->logger->debug('messaging.inbox_worker.reconnect_failed', ['exception' => $e::class]);
        }
    }
}
