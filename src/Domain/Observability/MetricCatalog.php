<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Observability;

/**
 * Every metric LRM emits, with the labels each may carry
 * (docs/observability/metrics.md). Nothing outside this list gets through, so a
 * label that could take unbounded values cannot be added by accident.
 */
final class MetricCatalog
{
    public const RECORDED = 'messaging_outbox_messages_recorded_total';

    public const PLANNED = 'messaging_deliveries_planned_total';

    public const ATTEMPTS = 'messaging_delivery_attempts_total';

    public const DURATION = 'messaging_delivery_duration_seconds';

    public const END_TO_END = 'messaging_delivery_end_to_end_seconds';

    public const DEFERRED = 'messaging_deliveries_deferred_total';

    public const DEAD_LETTERS = 'messaging_dead_letters_total';

    public const REPLAYS = 'messaging_replays_total';

    public const LEASE_EXPIRATIONS = 'messaging_lease_expirations_total';

    public const STALE_RESULTS = 'messaging_stale_results_discarded_total';

    public const SETTLE_REPAIRS = 'messaging_settle_repairs_total';

    public const CLAIM_BATCH_SIZE = 'messaging_claim_batch_size';

    public const CLAIM_DURATION = 'messaging_claim_duration_seconds';

    public const CIRCUIT_TRANSITIONS = 'messaging_circuit_transitions_total';

    public const INBOX_REQUESTS = 'messaging_inbox_requests_total';

    public const INBOX_DURATION = 'messaging_inbox_processing_duration_seconds';

    public const INTERNAL_ERRORS = 'messaging_worker_internal_errors_total';

    public const OUTBOX_BACKLOG = 'messaging_outbox_backlog';

    public const OUTBOX_OLDEST_PENDING = 'messaging_outbox_oldest_pending_age_seconds';

    public const INBOX_BACKLOG = 'messaging_inbox_backlog';

    public const INBOX_OLDEST_PENDING = 'messaging_inbox_oldest_pending_age_seconds';

    public const CIRCUITS = 'messaging_circuits';

    /** Labels that must never appear: each has unbounded values. */
    public const FORBIDDEN_LABELS = [
        'tenant_id', 'endpoint_id', 'message_id', 'delivery_id', 'inbox_message_id', 'url', 'worker_id',
        'http_status', 'failure_code', 'correlation_id', 'causation_id', 'idempotency_key', 'lease',
    ];

    /** The opt-in label, `observability.metric_labels.event_type`. */
    public const EVENT_TYPE = 'event_type';

    /**
     * @return array<string, array{MetricType, list<string>}> name => type, allowed labels
     */
    public static function all(): array
    {
        return [
            self::RECORDED => [MetricType::Counter, ['duplicate']],
            self::PLANNED => [MetricType::Counter, []],
            self::ATTEMPTS => [MetricType::Counter, ['outcome', 'failure_class', 'status_class']],
            self::DURATION => [MetricType::Histogram, ['outcome']],
            self::END_TO_END => [MetricType::Histogram, []],
            self::DEFERRED => [MetricType::Counter, ['reason']],
            self::DEAD_LETTERS => [MetricType::Counter, ['direction', 'failure_class']],
            self::REPLAYS => [MetricType::Counter, ['direction']],
            self::LEASE_EXPIRATIONS => [MetricType::Counter, ['direction', 'attempt_started']],
            self::STALE_RESULTS => [MetricType::Counter, ['direction']],
            self::SETTLE_REPAIRS => [MetricType::Counter, []],
            self::CLAIM_BATCH_SIZE => [MetricType::Histogram, ['direction']],
            self::CLAIM_DURATION => [MetricType::Histogram, ['direction', 'driver']],
            self::CIRCUIT_TRANSITIONS => [MetricType::Counter, ['to']],
            self::INBOX_REQUESTS => [MetricType::Counter, ['source', 'result']],
            self::INBOX_DURATION => [MetricType::Histogram, ['source', 'outcome']],
            self::INTERNAL_ERRORS => [MetricType::Counter, ['direction', 'stage']],
            self::OUTBOX_BACKLOG => [MetricType::Gauge, ['status']],
            self::OUTBOX_OLDEST_PENDING => [MetricType::Gauge, []],
            self::INBOX_BACKLOG => [MetricType::Gauge, ['status']],
            self::INBOX_OLDEST_PENDING => [MetricType::Gauge, []],
            self::CIRCUITS => [MetricType::Gauge, ['state']],
        ];
    }
}
