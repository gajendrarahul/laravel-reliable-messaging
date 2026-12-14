<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryReport;

/** The changing state of one worker run. */
final class WorkerRun
{
    /** Deliveries handled so far. */
    public int $processed = 0;

    public int $consecutiveInternalErrors = 0;

    /** @var array<string, int> result => deliveries */
    public array $results = [];

    /** Monotonic time of the last backlog collection. */
    public ?int $collectedAt = null;

    /** @var array<string, int> tenant id => monotonic time of its last recovery */
    public array $recoveredAt = [];

    /**
     * @param  (\Closure(DeliveryReport): void)|null  $onDelivery
     */
    public function __construct(
        public readonly string $workerId,
        public readonly WorkerOptions $options,
        public readonly StopConditions $conditions,
        /** Set in separate mode only. */
        public readonly ?TenantIterator $tenants,
        private readonly ?\Closure $onDelivery,
    ) {}

    public function record(DeliveryReport $report): void
    {
        $this->processed++;
        $this->results[$report->result->value] = ($this->results[$report->result->value] ?? 0) + 1;
        $this->consecutiveInternalErrors = $report->internalError ? $this->consecutiveInternalErrors + 1 : 0;

        if ($this->onDelivery !== null) {
            ($this->onDelivery)($report);
        }
    }

    /** The next claim size, so that max-jobs is never overshot. */
    public function claimSize(): int
    {
        return $this->options->maxJobs === 0
            ? $this->options->batch
            : max(0, min($this->options->batch, $this->options->maxJobs - $this->processed));
    }
}
