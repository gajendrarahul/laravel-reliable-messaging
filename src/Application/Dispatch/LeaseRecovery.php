<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

use Gajendrarahul\ReliableMessaging\Contracts\AttemptRepository;
use Gajendrarahul\ReliableMessaging\Contracts\AuditLog;
use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Contracts\RetryPolicy;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Audit\AuditEntry;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CompletionCommand;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryContext;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryDecision;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryLeaseExpired;
use Psr\Log\LoggerInterface;

/**
 * Takes back deliveries whose lease has expired, then repairs any message left
 * unsettled (docs/architecture/recovery-architecture.md). Safe to run at any
 * time, from any number of processes.
 */
final class LeaseRecovery
{
    private const LEASE_EXPIRED = 'lease_expired';

    /** The sweep leaves recent messages alone and takes a bounded bite. */
    private const SWEEP_MIN_AGE_SECONDS = 300;

    private const SWEEP_LIMIT = 100;

    public function __construct(
        private readonly TransactionRunner $transactions,
        private readonly ClaimStrategyFactory $claims,
        private readonly DeliveryRepository $deliveries,
        private readonly AttemptRepository $attempts,
        private readonly MessageRepository $messages,
        private readonly AuditLog $audit,
        private readonly RetryPolicy $retries,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly int $batchSize,
    ) {}

    /**
     * @param  TenantContext  $scope  chooses the connection
     */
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
            $total->merge($counts);
            $remaining -= $found;
        } while ($found === $size && $remaining > 0);

        $recovered = $total->total(RecoveryCounts::RELEASED) + $total->total(RecoveryCounts::RETRIED) + $total->total(RecoveryCounts::DEAD);

        if ($recovered > 0) {
            $this->logger->info('messaging.lease.recovered', [
                'worker_id' => $request->workerId,
                'released' => $total->total(RecoveryCounts::RELEASED),
                'retried' => $total->total(RecoveryCounts::RETRIED),
                'dead_lettered' => $total->total(RecoveryCounts::DEAD),
            ]);
        }

        $total->merge($this->sweep($scope, $request));

        return $total;
    }

    /**
     * One transaction (T6).
     *
     * @return array{int, RecoveryCounts} how many expired rows were found, and what happened to them
     */
    private function recoverBatch(TenantContext $scope, RecoveryRequest $request, int $size): array
    {
        return $this->transactions->run($scope, function (EventBuffer $events) use ($scope, $request, $size): array {
            $expired = $this->expired($scope, $request, $size);
            $counts = new RecoveryCounts;
            $messages = [];

            foreach ($expired as $delivery) {
                $tenant = new TenantContext($delivery->tenantId, $scope->connectionName);

                if ($delivery->attemptStarted) {
                    $decision = $this->decide($delivery);
                    $recovered = $this->abandon($tenant, $delivery, $decision);
                    $what = $decision->retries() ? RecoveryCounts::RETRIED : RecoveryCounts::DEAD;
                } else {
                    // Nothing was sent, so no attempt is used.
                    $recovered = $this->deliveries->release($tenant, $delivery->id, $delivery->lease);
                    $what = RecoveryCounts::RELEASED;
                }

                if (! $recovered) {
                    continue;
                }

                $counts->add($delivery->tenantId, $what);
                $messages[$delivery->messageId->value] = [$tenant, $delivery->messageId];

                if ($request->actor !== null) {
                    $this->audit->record($tenant, new AuditEntry(
                        'lease.recovered_manually',
                        'delivery',
                        $delivery->id->value,
                        $request->actor,
                        null,
                        ['previous_worker' => $delivery->leasedBy, 'outcome' => $what],
                    ));
                }

                $events->raise(new DeliveryLeaseExpired(
                    $delivery->tenantId,
                    $this->clock->now(),
                    $request->workerId,
                    $delivery->messageId->value,
                    $delivery->id->value,
                    $delivery->endpointId->value,
                    $delivery->attemptCount,
                    $delivery->attemptStarted,
                    $delivery->leasedBy,
                ));
            }

            // In id order, so concurrent runs lock shared messages the same way.
            ksort($messages, SORT_STRING);

            foreach ($messages as [$tenant, $messageId]) {
                $this->messages->settle($tenant, $messageId);
            }

            return [count($expired), $counts];
        });
    }

    /** Records the attempt that never reported back, then retries or gives up. */
    private function abandon(TenantContext $tenant, LeasedDelivery $delivery, RetryDecision $decision): bool
    {
        $command = $decision->delaySeconds === null
            ? CompletionCommand::deadLetter($delivery->id, $delivery->lease, FailureClass::Transient, self::LEASE_EXPIRED)
            : CompletionCommand::retry($delivery->id, $delivery->lease, $decision->delaySeconds, FailureClass::Transient, self::LEASE_EXPIRED);

        if (! $this->deliveries->complete($tenant, $command)) {
            return false;
        }

        $this->attempts->record($tenant, new AttemptRecord(
            deliveryId: $delivery->id,
            attemptNumber: $delivery->attemptCount,
            outcome: AttemptOutcome::Abandoned,
            workerId: $delivery->leasedBy,
            endpointConfigVersion: $delivery->endpointConfigVersion,
            failureClass: FailureClass::Transient,
            failureCode: self::LEASE_EXPIRED,
        ));

        return true;
    }

    private function decide(LeasedDelivery $delivery): RetryDecision
    {
        return $this->retries->decide(new RetryContext($delivery->attemptCount, $delivery->maxAttempts, FailureClass::Transient));
    }

    /**
     * @return list<LeasedDelivery>
     */
    private function expired(TenantContext $scope, RecoveryRequest $request, int $limit): array
    {
        return $this->claims->for($scope)->lockExpired(
            $scope,
            ClaimTarget::Deliveries,
            $limit,
            $request->tenants,
            $request->excludeTenants,
        );
    }

    /** On a healthy system this finds nothing. */
    private function sweep(TenantContext $scope, RecoveryRequest $request): RecoveryCounts
    {
        $counts = $this->transactions->run($scope, function () use ($scope, $request): RecoveryCounts {
            $counts = new RecoveryCounts;
            $unsettled = $this->messages->findUnsettled(
                $scope,
                self::SWEEP_LIMIT,
                self::SWEEP_MIN_AGE_SECONDS,
                $request->tenants,
                $request->excludeTenants,
            );

            foreach ($unsettled as $message) {
                $this->messages->settle(new TenantContext($message->tenantId, $scope->connectionName), $message->id);
                $counts->add($message->tenantId, RecoveryCounts::SETTLED);
            }

            return $counts;
        });

        if (! $counts->isEmpty()) {
            $this->logger->warning('messaging.settle.repaired', ['messages' => $counts->total(RecoveryCounts::SETTLED)]);
        }

        return $counts;
    }

    /** What recover() would do. Reads under the same locks and writes nothing. */
    private function preview(TenantContext $scope, RecoveryRequest $request): RecoveryCounts
    {
        return $this->transactions->run($scope, function () use ($scope, $request): RecoveryCounts {
            $counts = new RecoveryCounts;

            foreach ($this->expired($scope, $request, $request->limit) as $delivery) {
                $counts->add($delivery->tenantId, match (true) {
                    ! $delivery->attemptStarted => RecoveryCounts::RELEASED,
                    $this->decide($delivery)->retries() => RecoveryCounts::RETRIED,
                    default => RecoveryCounts::DEAD,
                });
            }

            $unsettled = $this->messages->findUnsettled($scope, self::SWEEP_LIMIT, self::SWEEP_MIN_AGE_SECONDS, $request->tenants, $request->excludeTenants);

            foreach ($unsettled as $message) {
                $counts->add($message->tenantId, RecoveryCounts::SETTLED);
            }

            return $counts;
        });
    }
}
