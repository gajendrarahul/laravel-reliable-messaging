<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability;

use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\AttemptOutcome;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitClosed;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitHalfOpened;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitOpened;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxDuplicateReceived;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageProcessed;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageReceived;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxMessageReplayed;
use Gajendrarahul\ReliableMessaging\Events\Inbox\InboxRequestRejected;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryAttemptFailed;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeferred;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryLeaseExpired;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryReplayed;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliverySucceeded;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageRecorded;
use Gajendrarahul\ReliableMessaging\Events\Outbox\StaleLeaseResultDiscarded;

/**
 * Turns lifecycle events into metrics. Events are published after commit, so a
 * rolled-back change is never counted. Everything that is not tied to an event
 * (claims, internal errors, settle repairs, backlog gauges) is recorded where it
 * happens.
 */
final class EventMetrics
{
    /** What `source` says when the name did not come from the configuration. */
    public const UNKNOWN_SOURCE = 'unknown';

    /**
     * @param  list<string>  $sources  the configured inbox sources, the only values `source` may take
     * @param  bool  $eventType  whether `event_type` is a label of the recorded counter
     */
    public function __construct(
        private readonly MetricsRecorder $metrics,
        private readonly array $sources = [],
        private readonly bool $eventType = false,
    ) {}

    public function handle(object $event): void
    {
        match (true) {
            $event instanceof MessageRecorded => $this->recorded($event),
            $event instanceof DeliverySucceeded => $this->succeeded($event),
            $event instanceof DeliveryAttemptFailed => $this->failed($event),
            $event instanceof DeliveryDeferred => $this->metrics->increment(MetricCatalog::DEFERRED, ['reason' => $event->reason]),
            $event instanceof DeliveryDeadLettered => $this->metrics->increment(MetricCatalog::DEAD_LETTERS, ['direction' => 'outbound', 'failure_class' => $event->failureClass ?? 'none']),
            $event instanceof InboxMessageDeadLettered => $this->metrics->increment(MetricCatalog::DEAD_LETTERS, ['direction' => 'inbound', 'failure_class' => $event->failureClass ?? 'none']),
            $event instanceof DeliveryReplayed => $this->metrics->increment(MetricCatalog::REPLAYS, ['direction' => 'outbound']),
            $event instanceof InboxMessageReplayed => $this->metrics->increment(MetricCatalog::REPLAYS, ['direction' => 'inbound']),
            $event instanceof DeliveryLeaseExpired => $this->metrics->increment(MetricCatalog::LEASE_EXPIRATIONS, ['direction' => 'outbound', 'attempt_started' => $event->attemptStarted ? 'true' : 'false']),
            $event instanceof StaleLeaseResultDiscarded => $this->metrics->increment(MetricCatalog::STALE_RESULTS, ['direction' => 'outbound']),
            $event instanceof CircuitOpened => $this->metrics->increment(MetricCatalog::CIRCUIT_TRANSITIONS, ['to' => 'open']),
            $event instanceof CircuitHalfOpened => $this->metrics->increment(MetricCatalog::CIRCUIT_TRANSITIONS, ['to' => 'half_open']),
            $event instanceof CircuitClosed => $this->metrics->increment(MetricCatalog::CIRCUIT_TRANSITIONS, ['to' => 'closed']),
            $event instanceof InboxMessageReceived => $this->inbox($event->source, 'accepted'),
            $event instanceof InboxDuplicateReceived => $this->inbox($event->source, 'duplicate'),
            $event instanceof InboxRequestRejected => $this->inbox($event->source, self::result($event->reason)),
            $event instanceof InboxMessageProcessed => $this->processed($event),
            default => null,
        };
    }

    /** How an inbox rejection is counted: the closed set of `result` values has no room for each reason. */
    public static function result(string $reason): string
    {
        return match ($reason) {
            'unauthorized' => 'rejected_signature',
            'payload_too_large' => 'rejected_size',
            'unknown_tenant', 'unknown_source' => 'rejected_tenant',
            default => 'error',
        };
    }

    private function recorded(MessageRecorded $event): void
    {
        $labels = ['duplicate' => $event->duplicate ? 'true' : 'false'];

        if ($this->eventType) {
            $labels['event_type'] = $event->eventType;
        }

        $this->metrics->increment(MetricCatalog::RECORDED, $labels);

        if (! $event->duplicate && $event->deliveryCount > 0) {
            $this->metrics->increment(MetricCatalog::PLANNED, [], $event->deliveryCount);
        }
    }

    private function succeeded(DeliverySucceeded $event): void
    {
        $this->metrics->increment(MetricCatalog::ATTEMPTS, [
            'outcome' => AttemptOutcome::Delivered->value,
            'failure_class' => 'none',
            'status_class' => self::statusClass($event->httpStatus),
        ]);
        $this->metrics->observe(MetricCatalog::DURATION, $event->durationMs / 1000, ['outcome' => AttemptOutcome::Delivered->value]);

        if ($event->endToEndSeconds !== null) {
            $this->metrics->observe(MetricCatalog::END_TO_END, $event->endToEndSeconds);
        }
    }

    private function failed(DeliveryAttemptFailed $event): void
    {
        $outcome = AttemptOutcome::failure(FailureClass::from($event->failureClass))->value;

        $this->metrics->increment(MetricCatalog::ATTEMPTS, [
            'outcome' => $outcome,
            'failure_class' => $event->failureClass,
            'status_class' => self::statusClass($event->httpStatus),
        ]);

        if ($event->durationMs !== null) {
            $this->metrics->observe(MetricCatalog::DURATION, $event->durationMs / 1000, ['outcome' => $outcome]);
        }
    }

    private function processed(InboxMessageProcessed $event): void
    {
        $this->metrics->observe(MetricCatalog::INBOX_DURATION, $event->durationMs / 1000, [
            'source' => $this->source($event->source),
            'outcome' => 'processed',
        ]);
    }

    private function inbox(?string $source, string $result): void
    {
        $this->metrics->increment(MetricCatalog::INBOX_REQUESTS, [
            'source' => $this->source($source),
            'result' => $result,
        ]);
    }

    private function source(?string $source): string
    {
        return $source !== null && in_array($source, $this->sources, true) ? $source : self::UNKNOWN_SOURCE;
    }

    private static function statusClass(?int $status): string
    {
        return $status === null || $status < 100 || $status > 599 ? 'none' : intdiv($status, 100).'xx';
    }
}
