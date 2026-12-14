<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Observability;

/** The `observability` configuration, after validation. */
final readonly class ObservabilitySettings
{
    public function __construct(
        /** The log channel, or null for the application's default. */
        public ?string $logChannel,
        /** Whether a successful delivery is logged at INFO instead of DEBUG. */
        public bool $logSuccessAtInfo,
        /** A class implementing MetricsRecorder, or null for no metrics. */
        public ?string $metricsRecorder,
        /** Seconds between two collections of the backlog gauges. */
        public int $backlogCollectIntervalSeconds,
        /** Whether `event_type` is a label of the recorded counter. */
        public bool $eventTypeLabel,
        /** Whether DeliverySucceeded is published at all. */
        public bool $deliverySucceededEvent,
        /** Whether an incoming X-Correlation-Id is believed. */
        public bool $trustIncomingCorrelation,
    ) {}
}
