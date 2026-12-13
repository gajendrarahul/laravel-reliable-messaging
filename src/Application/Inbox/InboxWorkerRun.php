<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Inbox;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopConditions;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\TenantIterator;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;

/** The changing state of one inbox worker run. */
final class InboxWorkerRun
{
    /** Messages handled so far. */
    public int $processed = 0;

    public int $consecutiveInternalErrors = 0;

    /** @var array<string, int> result => messages */
    public array $results = [];

    /** @var array<string, int> tenant id => monotonic time of its last recovery */
    public array $recoveredAt = [];

    /**
     * @param  (\Closure(InboxRunReport): void)|null  $onMessage
     */
    public function __construct(
        public readonly string $workerId,
        public readonly WorkerOptions $options,
        public readonly StopConditions $conditions,
        /** Set in separate mode only. */
        public readonly ?TenantIterator $tenants,
        private readonly ?\Closure $onMessage,
    ) {}

    public function record(InboxRunReport $report): void
    {
        $this->processed++;
        $this->results[$report->result->value] = ($this->results[$report->result->value] ?? 0) + 1;
        $this->consecutiveInternalErrors = $report->internalError ? $this->consecutiveInternalErrors + 1 : 0;

        if ($this->onMessage !== null) {
            ($this->onMessage)($report);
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
