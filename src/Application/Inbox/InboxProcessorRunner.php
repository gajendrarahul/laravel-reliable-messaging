<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Inbox;

use Gajendrarahul\ReliableMessaging\Contracts\HostTransaction;
use Gajendrarahul\ReliableMessaging\Contracts\InboxRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Gajendrarahul\ReliableMessaging\Contracts\RetryPolicy;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Contracts\WorkerDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxAttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxAttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxCompletion;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\LeasedInboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ProcessingContext;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ProcessingFailure;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\UnhandledEventPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContextStack;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryContext;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\ProcessorBrokeTransaction;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageProcessed;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageSkipped;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxProcessingFailed;
use Psr\Log\LoggerInterface;

/**
 * Runs the processor of one claimed message.
 *
 * T8 is one transaction: lock the row with the lease, run the processor, mark the
 * message processed and write the history. The processor's writes and the mark
 * commit together or not at all. A failure rolls T8 back, including everything
 * the processor wrote, and T9 stores what happened in a transaction of its own.
 *
 * No processor is called without the lease: the row is locked with the lease token
 * in the WHERE clause, and a message that is not locked is not processed.
 */
final class InboxProcessorRunner
{
    public function __construct(
        private readonly TransactionRunner $transactions,
        private readonly InboxRepository $inbox,
        private readonly ProcessorRegistry $processors,
        private readonly ProcessorOutcomeClassifier $classifier,
        private readonly RetryPolicy $retries,
        private readonly HostTransaction $host,
        private readonly WorkerDatabase $database,
        private readonly MessageContextStack $contexts,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly MetricsRecorder $metrics,
        private readonly UnhandledEventPolicy $unhandled,
        private readonly int $leaseSeconds,
    ) {}

    public function process(TenantContext $tenant, LeasedInboxMessage $leased, string $workerId): InboxRunReport
    {
        $attempt = $this->inbox->beginAttempt($tenant, $leased->id, $leased->lease, $this->leaseSeconds);

        // Another worker owns it now. It must not be touched.
        if ($attempt === null) {
            $this->logger->warning('messaging.inbox.lease_lost_before_run', $this->context($tenant, $leased, null, $workerId));

            return new InboxRunReport(InboxRunResult::Lost, $leased);
        }

        $class = $this->processors->classFor($leased->source, $leased->eventType);

        if ($class === null) {
            return $this->unhandled($tenant, $leased, $attempt, $workerId);
        }

        $started = $this->clock->monotonicNanos();

        try {
            $done = $this->transaction($tenant, $leased, $class, $attempt, $workerId, $started);
        } catch (\Throwable $e) {
            // A processor may have left a transaction open, or closed the one it was given.
            $this->host->rollBackAll($tenant->connectionName);

            if ($this->database->lostConnection($e)) {
                throw $e;
            }

            return $this->failed($tenant, $leased, $attempt, $workerId, $class, $this->classifier->classify($e), $this->millis($started));
        }

        if ($done === null) {
            $this->logger->warning('messaging.inbox.lease_lost_during_run', $this->context($tenant, $leased, $attempt, $workerId));

            return new InboxRunReport(InboxRunResult::Lost, $leased, $attempt);
        }

        if ($done > $this->leaseSeconds * 1000) {
            // It still committed: the row lock kept recovery away.
            $this->logger->warning('messaging.inbox.lease_exceeded', $this->context($tenant, $leased, $attempt, $workerId) + ['duration_ms' => $done, 'lease_seconds' => $this->leaseSeconds]);
        }

        $this->logger->debug('messaging.inbox.processed', $this->context($tenant, $leased, $attempt, $workerId) + ['processor' => $class]);

        return new InboxRunReport(InboxRunResult::Processed, $leased, $attempt, $done);
    }

    /**
     * T8.
     *
     * @param  class-string  $class
     * @return int|null how long the run took in milliseconds, or null when the lease was lost and nothing was run
     */
    private function transaction(TenantContext $tenant, LeasedInboxMessage $leased, string $class, int $attempt, string $workerId, int $started): ?int
    {
        // The host's processor runs inside this transaction, so the statement time is not limited (docs/database/postgresql-strategy.md).
        $result = $this->transactions->run($tenant, function (EventBuffer $events) use ($tenant, $leased, $class, $attempt, $workerId, $started): ?int {
            $message = $this->inbox->lockForProcessing($tenant, $leased->id, $leased->lease);

            if ($message === null) {
                return null;
            }

            $this->run($tenant, $message, $class, $attempt);

            $duration = $this->millis($started);

            if (! $this->inbox->complete($tenant, InboxCompletion::processed($leased->id, $leased->lease))) {
                // The row is locked by this transaction, so this cannot happen. If it does, nothing may commit.
                throw new \LogicException("Inbox message {$leased->id} could not be marked processed while locked.");
            }

            $this->inbox->recordAttempt($tenant, new InboxAttemptRecord(
                $leased->id, $attempt, InboxAttemptOutcome::Processed, $workerId, $class, null, null, $duration,
            ));
            $events->raise(new InboxMessageProcessed($tenant->tenantId, $message->correlationId, $this->clock->now(), $workerId, $leased->id, $class, $attempt, $duration, $leased->source));

            return $duration;
        }, false);

        return is_int($result) || $result === null ? $result : throw new \LogicException('The processing transaction returned something unexpected.');
    }

    /**
     * Calls the processor and makes sure it left the transaction as it found it.
     *
     * @param  class-string  $class
     */
    private function run(TenantContext $tenant, InboxMessage $message, string $class, int $attempt): void
    {
        $processor = $this->processors->make($class);
        $context = new ProcessingContext($tenant, $attempt, $message->correlationId, $message->id);
        $level = $this->host->level($tenant->connectionName);

        $this->contexts->run($context->messageContext(), static function () use ($processor, $message, $context): void {
            $processor->process($message, $context);
        });

        $after = $this->host->level($tenant->connectionName);

        if ($after !== $level) {
            throw new ProcessorBrokeTransaction(sprintf(
                'The processor %s left the transaction at level %d; it was at %d when the processor was called. A processor must not begin, commit or roll back a transaction of its own on the connection it is given.',
                $class,
                $after,
                $level,
            ));
        }
    }

    /**
     * T9: stores a failure, in a transaction of its own after T8 rolled back.
     *
     * @param  class-string|null  $class
     */
    private function failed(TenantContext $tenant, LeasedInboxMessage $leased, int $attempt, string $workerId, ?string $class, ProcessingFailure $failure, int $durationMs): InboxRunReport
    {
        $decision = $this->retries->decide(new RetryContext($attempt, $leased->maxAttempts, $failure->class, null, 'inbound'));
        // LRM holds to this whatever the policy says.
        $retry = $failure->class === FailureClass::Transient && $attempt < $leased->maxAttempts && $decision->retries();
        $delay = $decision->delaySeconds ?? 0;

        $command = $retry
            ? InboxCompletion::retry($leased->id, $leased->lease, $delay, $failure->class, $failure->code)
            : InboxCompletion::deadLetter($leased->id, $leased->lease, $failure->class, $failure->code);
        $record = new InboxAttemptRecord(
            $leased->id, $attempt, InboxAttemptOutcome::failure($failure->class), $workerId, $class, $failure->class, $failure->code, $durationMs, $failure->message,
        );
        $reason = $retry ? null : ($failure->class === FailureClass::Transient ? 'attempts_exhausted' : 'not_retryable');

        try {
            $stored = $this->transactions->run($tenant, function (EventBuffer $events) use ($tenant, $leased, $command, $record, $attempt, $workerId, $failure, $retry, $delay, $reason): bool {
                // A lost lease means writing nothing at all.
                if (! $this->inbox->complete($tenant, $command)) {
                    return false;
                }

                $this->inbox->recordAttempt($tenant, $record);
                $now = $this->clock->now();
                $events->raise(new InboxProcessingFailed(
                    $tenant->tenantId, null, $now, $workerId, $leased->id, $attempt, $failure->class, $failure->code,
                    $retry ? $now->modify("+{$delay} seconds") : null,
                ));

                if (! $retry) {
                    $events->raise(new InboxMessageDeadLettered($tenant->tenantId, null, $now, $workerId, $leased->id, (string) $reason, $attempt, $failure->class->value));
                }

                return true;
            });
        } catch (\Throwable $e) {
            if ($this->database->lostConnection($e)) {
                throw $e;
            }

            $this->logger->error('messaging.inbox.outcome_not_stored', $this->context($tenant, $leased, $attempt, $workerId) + ['exception' => $e::class]);

            $this->metrics->increment(MetricCatalog::INTERNAL_ERRORS, ['direction' => 'inbound', 'stage' => 'record_outcome']);

            return new InboxRunReport(InboxRunResult::Unrecorded, $leased, $attempt, $durationMs, true);
        }

        if ($stored !== true) {
            $this->logger->warning('messaging.inbox.stale_result_discarded', $this->context($tenant, $leased, $attempt, $workerId));

            return new InboxRunReport(InboxRunResult::Lost, $leased, $attempt, $durationMs);
        }

        $this->logger->log(
            $failure->class === FailureClass::Transient ? 'warning' : 'error',
            $retry ? 'messaging.inbox.failed' : 'messaging.inbox.dead_lettered',
            $this->context($tenant, $leased, $attempt, $workerId) + ['failure_class' => $failure->class->value, 'failure_code' => $failure->code],
        );

        return new InboxRunReport($retry ? InboxRunResult::Retry : InboxRunResult::Dead, $leased, $attempt, $durationMs);
    }

    /** No processor is configured for the message: the policy decides. */
    private function unhandled(TenantContext $tenant, LeasedInboxMessage $leased, int $attempt, string $workerId): InboxRunReport
    {
        if ($this->unhandled === UnhandledEventPolicy::DeadLetter) {
            return $this->failed(
                $tenant,
                $leased,
                $attempt,
                $workerId,
                null,
                new ProcessingFailure(FailureClass::Configuration, 'no_processor', 'No processor is configured for this source and event type.'),
                0,
            );
        }

        try {
            $stored = $this->transactions->run($tenant, function (EventBuffer $events) use ($tenant, $leased, $attempt, $workerId): bool {
                if (! $this->inbox->complete($tenant, InboxCompletion::skipped($leased->id, $leased->lease, 'no_processor'))) {
                    return false;
                }

                $this->inbox->recordAttempt($tenant, new InboxAttemptRecord(
                    $leased->id, $attempt, InboxAttemptOutcome::Skipped, $workerId, null, null, 'no_processor', 0,
                ));
                $events->raise(new InboxMessageSkipped($tenant->tenantId, null, $this->clock->now(), $workerId, $leased->id, $leased->eventType));

                return true;
            });
        } catch (\Throwable $e) {
            if ($this->database->lostConnection($e)) {
                throw $e;
            }

            $this->logger->error('messaging.inbox.outcome_not_stored', $this->context($tenant, $leased, $attempt, $workerId) + ['exception' => $e::class]);

            $this->metrics->increment(MetricCatalog::INTERNAL_ERRORS, ['direction' => 'inbound', 'stage' => 'record_outcome']);

            return new InboxRunReport(InboxRunResult::Unrecorded, $leased, $attempt, 0, true);
        }

        return new InboxRunReport($stored === true ? InboxRunResult::Skipped : InboxRunResult::Lost, $leased, $attempt);
    }

    private function millis(int $startedNanos): int
    {
        return intdiv($this->clock->monotonicNanos() - $startedNanos, 1_000_000);
    }

    /**
     * What a log line may say: ids, never the payload.
     *
     * @return array<string, mixed>
     */
    private function context(TenantContext $tenant, LeasedInboxMessage $leased, ?int $attempt, string $workerId): array
    {
        return [
            'tenant_id' => $tenant->tenantId,
            'inbox_message_id' => $leased->id,
            'source' => $leased->source,
            'attempt' => $attempt,
            'worker_id' => $workerId,
        ];
    }
}
