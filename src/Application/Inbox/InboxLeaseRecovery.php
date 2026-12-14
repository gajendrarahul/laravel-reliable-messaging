<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Inbox;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryCounts;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Contracts\AuditLog;
use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\InboxRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Gajendrarahul\ReliableMessaging\Contracts\RetryPolicy;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Audit\AuditEntry;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxAttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxAttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxCompletion;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\LeasedInboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryContext;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryDecision;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxProcessingFailed;
use Psr\Log\LoggerInterface;

/**
 * Takes back inbox messages whose lease has expired, as LeaseRecovery does for
 * deliveries. A message whose processing transaction is still running holds its
 * row lock, so it is skipped, never taken from under a live processor.
 *
 * A run that never reported back wrote nothing: its transaction died with the
 * worker, and everything the processor wrote died with it.
 */
final class InboxLeaseRecovery
{
    private const LEASE_EXPIRED = 'lease_expired';

    public function __construct(
        private readonly TransactionRunner $transactions,
        private readonly ClaimStrategyFactory $claims,
        private readonly InboxRepository $inbox,
        private readonly AuditLog $audit,
        private readonly RetryPolicy $retries,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly MetricsRecorder $metrics,
        private readonly int $batchSize,
    ) {}

    public function recover(TenantContext $scope, RecoveryRequest $request): RecoveryCounts
    {
        $total = new RecoveryCounts;

        if ($request->dryRun) {
            return $this->preview($scope, $request);
        }

        $remaining = $request->limit;

        do {
            $size = min($this->batchSize, $remaining);
            [$found, $counts] = $this->recoverBatch($scope, $request, $size);
            $this->count($counts);
            $total->merge($counts);
            $remaining -= $found;
        } while ($found === $size && $remaining > 0);

        if (! $total->isEmpty()) {
            $this->logger->info('messaging.inbox.lease_recovered', [
                'worker_id' => $request->workerId,
                'released' => $total->total(RecoveryCounts::RELEASED),
                'retried' => $total->total(RecoveryCounts::RETRIED),
                'dead_lettered' => $total->total(RecoveryCounts::DEAD),
            ]);
        }

        return $total;
    }

    /** After the batch committed: a lease that expired is counted once, by whether the processor had been called. */
    private function count(RecoveryCounts $counts): void
    {
        $started = $counts->total(RecoveryCounts::RETRIED) + $counts->total(RecoveryCounts::DEAD);
        $unstarted = $counts->total(RecoveryCounts::RELEASED);

        foreach ([['true', $started], ['false', $unstarted]] as [$label, $number]) {
            if ($number > 0) {
                $this->metrics->increment(MetricCatalog::LEASE_EXPIRATIONS, ['direction' => 'inbound', 'attempt_started' => $label], (float) $number);
            }
        }
    }

    /**
     * One transaction.
     *
     * @return array{int, RecoveryCounts} how many expired rows were found, and what happened to them
     */
    private function recoverBatch(TenantContext $scope, RecoveryRequest $request, int $size): array
    {
        return $this->transactions->run($scope, function (EventBuffer $events) use ($scope, $request, $size): array {
            $expired = $this->expired($scope, $request, $size);
            $counts = new RecoveryCounts;

            foreach ($expired as $message) {
                $tenant = new TenantContext($message->tenantId, $scope->connectionName);
                $decision = null;

                if ($message->attemptStarted) {
                    $decision = $this->decide($message);
                    $recovered = $this->abandon($tenant, $message, $decision);
                    $what = $decision->retries() ? RecoveryCounts::RETRIED : RecoveryCounts::DEAD;
                } else {
                    // The processor was never called, so no run is used.
                    $recovered = $this->inbox->release($tenant, $message->id, $message->lease);
                    $what = RecoveryCounts::RELEASED;
                }

                if (! $recovered) {
                    continue;
                }

                $counts->add($message->tenantId, $what);

                if ($request->actor !== null) {
                    $this->audit->record($tenant, new AuditEntry(
                        'lease.recovered_manually',
                        'inbox_message',
                        $message->id,
                        $request->actor,
                        null,
                        ['previous_worker' => $message->leasedBy, 'outcome' => $what],
                    ));
                }

                if ($decision !== null) {
                    $events->raise($this->whatNext($message, $decision, $request->workerId));

                    if (! $decision->retries()) {
                        $events->raise(new InboxMessageDeadLettered($message->tenantId, null, $this->clock->now(), $request->workerId, $message->id, 'attempts_exhausted', $message->attemptCount, 'transient'));
                    }
                }
            }

            return [count($expired), $counts];
        });
    }

    private function whatNext(LeasedInboxMessage $message, RetryDecision $decision, ?string $workerId): InboxProcessingFailed
    {
        $now = $this->clock->now();

        return new InboxProcessingFailed(
            $message->tenantId,
            null,
            $now,
            $workerId,
            $message->id,
            $message->attemptCount,
            FailureClass::Transient,
            self::LEASE_EXPIRED,
            $decision->delaySeconds === null ? null : $now->modify("+{$decision->delaySeconds} seconds"),
        );
    }

    /** Records the run that never reported back, then retries or gives up. */
    private function abandon(TenantContext $tenant, LeasedInboxMessage $message, RetryDecision $decision): bool
    {
        $command = $decision->delaySeconds === null
            ? InboxCompletion::deadLetter($message->id, $message->lease, FailureClass::Transient, self::LEASE_EXPIRED)
            : InboxCompletion::retry($message->id, $message->lease, $decision->delaySeconds, FailureClass::Transient, self::LEASE_EXPIRED);

        if (! $this->inbox->complete($tenant, $command)) {
            return false;
        }

        $this->inbox->recordAttempt($tenant, new InboxAttemptRecord(
            $message->id,
            $message->attemptCount,
            InboxAttemptOutcome::Abandoned,
            $message->leasedBy === '' ? 'unknown' : $message->leasedBy,
            null,
            FailureClass::Transient,
            self::LEASE_EXPIRED,
        ));

        return true;
    }

    private function decide(LeasedInboxMessage $message): RetryDecision
    {
        return $this->retries->decide(new RetryContext($message->attemptCount, $message->maxAttempts, FailureClass::Transient, null, 'inbound'));
    }

    /**
     * @return list<LeasedInboxMessage>
     */
    private function expired(TenantContext $scope, RecoveryRequest $request, int $limit): array
    {
        return $this->claims->for($scope)->lockExpiredInbox($scope, $limit, $request->tenants, $request->excludeTenants);
    }

    /** What recover() would do. Reads under the same locks and writes nothing. */
    private function preview(TenantContext $scope, RecoveryRequest $request): RecoveryCounts
    {
        return $this->transactions->run($scope, function () use ($scope, $request): RecoveryCounts {
            $counts = new RecoveryCounts;

            foreach ($this->expired($scope, $request, $request->limit) as $message) {
                $counts->add($message->tenantId, match (true) {
                    ! $message->attemptStarted => RecoveryCounts::RELEASED,
                    $this->decide($message)->retries() => RecoveryCounts::RETRIED,
                    default => RecoveryCounts::DEAD,
                });
            }

            return $counts;
        });
    }
}
