<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

final readonly class WorkerSummary
{
    private const FAILURES = ['internal_errors', 'database_unreachable'];

    /**
     * @param  array<string, int>  $results  result => deliveries
     */
    public function __construct(
        public string $workerId,
        public string $reason,
        public int $processed,
        public array $results,
    ) {}

    /** True when a supervisor should treat the stop as a failure. */
    public function failed(): bool
    {
        return in_array($this->reason, self::FAILURES, true);
    }
}
