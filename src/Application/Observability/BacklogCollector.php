<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Observability;

use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Gajendrarahul\ReliableMessaging\Contracts\StatusReader;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitState;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Domain\Status\StatusRequest;
use Gajendrarahul\ReliableMessaging\Domain\Status\TenantStatus;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/**
 * Sets the backlog gauges (docs/observability/metrics.md). The figures are
 * totals over the tenants of a database: a tenant id would be a label of
 * unbounded values, so there is none.
 */
final class BacklogCollector
{
    private const OUTBOX_STATES = ['pending', 'in_flight', 'dead_lettered'];

    private const INBOX_STATES = ['pending', 'processing', 'dead_lettered'];

    public function __construct(
        private readonly StatusReader $reader,
        private readonly MetricsRecorder $metrics,
    ) {}

    /**
     * Reads one database and sets the gauges from it. Not called for separate
     * mode, where a gauge from one tenant would replace the one from another.
     *
     * @param  list<string>|null  $tenants
     */
    public function collect(TenantContext $scope, ?array $tenants): void
    {
        $this->publish($this->reader->read($scope, $tenants, new StatusRequest(null, false))->tenants);
    }

    /**
     * @param  array<string, TenantStatus>  $statuses
     */
    public function publish(array $statuses): void
    {
        $outbox = array_fill_keys(self::OUTBOX_STATES, 0);
        $inbox = array_fill_keys(self::INBOX_STATES, 0);
        $circuits = array_fill_keys(array_column(CircuitState::cases(), 'value'), 0);
        $oldest = 0;
        $inboxOldest = 0;

        foreach ($statuses as $status) {
            foreach (self::OUTBOX_STATES as $state) {
                $outbox[$state] += $status->deliveries[$state] ?? 0;
            }

            foreach (self::INBOX_STATES as $state) {
                $inbox[$state] += $status->inbox[$state] ?? 0;
            }

            foreach ($circuits as $state => $ignored) {
                $circuits[$state] += $status->circuits[$state] ?? 0;
            }

            $oldest = max($oldest, $status->oldestPendingAgeSeconds ?? 0);
            $inboxOldest = max($inboxOldest, $status->inboxOldestPendingAgeSeconds ?? 0);
        }

        foreach ($outbox as $state => $count) {
            $this->metrics->gauge(MetricCatalog::OUTBOX_BACKLOG, (float) $count, ['status' => $state]);
        }

        foreach ($inbox as $state => $count) {
            $this->metrics->gauge(MetricCatalog::INBOX_BACKLOG, (float) $count, ['status' => $state]);
        }

        foreach ($circuits as $state => $count) {
            $this->metrics->gauge(MetricCatalog::CIRCUITS, (float) $count, ['state' => $state]);
        }

        $this->metrics->gauge(MetricCatalog::OUTBOX_OLDEST_PENDING, (float) $oldest);
        $this->metrics->gauge(MetricCatalog::INBOX_OLDEST_PENDING, (float) $inboxOldest);
    }
}
