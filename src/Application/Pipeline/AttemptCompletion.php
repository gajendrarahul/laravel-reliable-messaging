<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline;

use Gajendrarahul\ReliableMessaging\Application\SettlementEvents;
use Gajendrarahul\ReliableMessaging\Contracts\AttemptRepository;
use Gajendrarahul\ReliableMessaging\Contracts\CircuitBreaker;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Contracts\RetryPolicy;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitChange;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitDecision;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitTransition;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptRecord;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CompletionCommand;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeliveryStatus;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryContext;
use Gajendrarahul\ReliableMessaging\Domain\Retry\RetryDecision;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EventBuffer;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitClosed;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitOpened;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryAttemptFailed;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryRetryScheduled;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliverySucceeded;
use Gajendrarahul\ReliableMessaging\Events\Outbox\StaleLeaseResultDiscarded;
use Psr\Log\LoggerInterface;

/**
 * Stores how an attempt ended, in one transaction and in the global lock order:
 * delivery, attempt, circuit breaker, message (T4).
 */
final class AttemptCompletion
{
    public function __construct(
        private readonly TransactionRunner $transactions,
        private readonly DeliveryRepository $deliveries,
        private readonly AttemptRepository $attempts,
        private readonly MessageRepository $messages,
        private readonly CircuitBreaker $circuit,
        private readonly RetryPolicy $retries,
        private readonly EventPublisher $events,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
    ) {}

    public function succeeded(DeliveryState $state): DeliveryResult
    {
        $result = $state->result();

        return $this->store(
            $state,
            CompletionCommand::delivered($state->delivery->id, $state->delivery->lease, $result->httpStatus),
            $this->attempt($state, AttemptOutcome::Delivered),
        );
    }

    /** Retries or dead-letters, as the retry policy decides. */
    public function failed(DeliveryState $state, FailureClass $class, string $code, ?string $errorMessage = null): DeliveryResult
    {
        $delivery = $state->delivery;
        $httpStatus = $state->result?->httpStatus;
        $decision = $this->retries->decide(new RetryContext($state->attempt(), $delivery->maxAttempts, $class, $state->retryAfterSeconds));

        $command = $decision->delaySeconds === null
            ? CompletionCommand::deadLetter($delivery->id, $delivery->lease, $class, $code, $httpStatus)
            : CompletionCommand::retry($delivery->id, $delivery->lease, $decision->delaySeconds, $class, $code, $httpStatus);

        return $this->store($state, $command, $this->attempt($state, AttemptOutcome::failure($class), $class, $code, $errorMessage), $decision);
    }

    private function attempt(
        DeliveryState $state,
        AttemptOutcome $outcome,
        ?FailureClass $class = null,
        ?string $code = null,
        ?string $errorMessage = null,
    ): AttemptRecord {
        return new AttemptRecord(
            deliveryId: $state->delivery->id,
            attemptNumber: $state->attempt(),
            outcome: $outcome,
            workerId: $state->workerId,
            endpointConfigVersion: $state->endpoint->configVersion ?? $state->delivery->endpointConfigVersion,
            failureClass: $class,
            failureCode: $code,
            httpStatus: $state->result?->httpStatus,
            durationMs: $state->result?->durationMs,
            errorMessage: $errorMessage,
            responseExcerpt: $state->responseExcerpt,
            secretVersion: $state->secretVersion,
            retryAfterSeconds: $state->retryAfterSeconds,
        );
    }

    private function store(DeliveryState $state, CompletionCommand $command, AttemptRecord $attempt, ?RetryDecision $decision = null): DeliveryResult
    {
        $stored = $this->transactions->run($state->tenant, function (EventBuffer $events) use ($state, $command, $attempt, $decision): bool {
            // A lost lease means writing nothing at all.
            if (! $this->deliveries->complete($state->tenant, $command)) {
                return false;
            }

            $this->attempts->record($state->tenant, $attempt);
            $change = $this->circuit->recordOutcome(
                $state->tenant,
                $state->delivery->endpointId,
                $state->circuit ?? CircuitDecision::allow(),
                $attempt->outcome,
                $attempt->failureCode,
            );
            $settlement = $this->messages->settle($state->tenant, $state->delivery->messageId);
            $events->raise($this->event($state, $attempt));

            if ($change !== null) {
                $events->raise($this->circuitEvent($state, $change));
            }

            if ($decision !== null) {
                $events->raise($this->whatNext($state, $decision, $attempt));
            }

            SettlementEvents::raise($events, $state->tenant->tenantId, $state->delivery->messageId, $settlement, $this->clock->now(), $state->workerId);

            return true;
        });

        $context = [
            'tenant_id' => $state->tenant->tenantId,
            'message_id' => $state->delivery->messageId->value,
            'delivery_id' => $state->delivery->id->value,
            'endpoint_id' => $state->delivery->endpointId->value,
            'attempt' => $attempt->attemptNumber,
            'worker_id' => $state->workerId,
            'http_status' => $attempt->httpStatus,
            'failure_class' => $attempt->failureClass?->value,
            'failure_code' => $attempt->failureCode,
        ];

        if (! $stored) {
            $this->logger->warning('messaging.delivery.stale_result_discarded', $context + ['outcome' => $attempt->outcome->value]);
            $this->events->publish(new StaleLeaseResultDiscarded(
                $state->tenant->tenantId,
                $state->message?->correlationId,
                $this->clock->now(),
                $state->workerId,
                $state->delivery->messageId->value,
                $state->delivery->id->value,
                $state->delivery->endpointId->value,
                $attempt->attemptNumber,
                $attempt->outcome->value,
            ));

            return DeliveryResult::Stale;
        }

        if ($command->status === DeliveryStatus::Delivered) {
            $this->logger->debug('messaging.delivery.succeeded', $context);

            return DeliveryResult::Delivered;
        }

        $this->logger->log($attempt->failureClass === FailureClass::Transient ? 'warning' : 'error', 'messaging.delivery.failed', $context);

        if ($command->status === DeliveryStatus::DeadLettered) {
            $this->logger->warning('messaging.delivery.dead_lettered', $context);

            return DeliveryResult::Dead;
        }

        return DeliveryResult::Retry;
    }

    private function circuitEvent(DeliveryState $state, CircuitChange $change): CircuitOpened|CircuitClosed
    {
        $endpoint = $state->delivery->endpointId->value;

        if ($change->transition === CircuitTransition::Closed) {
            return new CircuitClosed($state->tenant->tenantId, $this->clock->now(), $state->workerId, $endpoint, (int) $change->openSeconds);
        }

        return new CircuitOpened(
            $state->tenant->tenantId,
            $this->clock->now(),
            $state->workerId,
            $endpoint,
            $change->consecutiveFailures,
            $change->nextProbeAt ?? $this->clock->now(),
        );
    }

    /** After a failure: try again later, or give up. */
    private function whatNext(DeliveryState $state, RetryDecision $decision, AttemptRecord $attempt): DeliveryRetryScheduled|DeliveryDeadLettered
    {
        $delivery = $state->delivery;
        $now = $this->clock->now();

        if ($decision->delaySeconds === null) {
            return new DeliveryDeadLettered(
                $state->tenant->tenantId,
                $state->message?->correlationId,
                $now,
                $state->workerId,
                $delivery->messageId->value,
                $delivery->id->value,
                $delivery->endpointId->value,
                (string) $decision->deadLetterReason,
                $attempt->attemptNumber,
                $attempt->failureClass?->value,
            );
        }

        return new DeliveryRetryScheduled(
            $state->tenant->tenantId,
            $state->message?->correlationId,
            $now,
            $state->workerId,
            $delivery->messageId->value,
            $delivery->id->value,
            $delivery->endpointId->value,
            $attempt->attemptNumber,
            $now->modify("+{$decision->delaySeconds} seconds"),
            $decision->delaySeconds,
        );
    }

    private function event(DeliveryState $state, AttemptRecord $attempt): DeliverySucceeded|DeliveryAttemptFailed
    {
        $delivery = $state->delivery;

        if ($attempt->failureClass === null) {
            return new DeliverySucceeded(
                $state->tenant->tenantId,
                $state->message?->correlationId,
                $this->clock->now(),
                $state->workerId,
                $delivery->messageId->value,
                $delivery->id->value,
                $delivery->endpointId->value,
                $attempt->attemptNumber,
                (int) $attempt->httpStatus,
                (int) $attempt->durationMs,
                $state->message === null ? null : max(0.0, (float) ($this->clock->now()->format('U.u')) - (float) $state->message->recordedAt->format('U.u')),
            );
        }

        return new DeliveryAttemptFailed(
            $state->tenant->tenantId,
            $state->message?->correlationId,
            $this->clock->now(),
            $state->workerId,
            $delivery->messageId->value,
            $delivery->id->value,
            $delivery->endpointId->value,
            $attempt->attemptNumber,
            $attempt->failureClass->value,
            (string) $attempt->failureCode,
            $attempt->httpStatus,
            $attempt->durationMs,
        );
    }
}
