<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Dispatch;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;

/** Why a worker should stop. Checked between batches. */
final class StopConditions
{
    private readonly int $startedAt;

    /** @var \Closure(): int */
    private readonly \Closure $memory;

    /**
     * @param  (\Closure(): int)|null  $memory  bytes in use
     */
    public function __construct(
        private readonly WorkerOptions $options,
        private readonly StopSignal $signal,
        private readonly Clock $clock,
        ?\Closure $memory = null,
    ) {
        $this->startedAt = $clock->monotonicNanos();
        $this->memory = $memory ?? static fn (): int => memory_get_usage(true);
    }

    /** @phpstan-impure */
    public function reason(int $processed): ?string
    {
        if ($this->signal->requested()) {
            return 'signal';
        }

        if ($this->options->maxJobs > 0 && $processed >= $this->options->maxJobs) {
            return 'max_jobs';
        }

        if ($this->options->maxTimeSeconds > 0
            && $this->clock->monotonicNanos() - $this->startedAt >= $this->options->maxTimeSeconds * 1_000_000_000
        ) {
            return 'max_time';
        }

        if (($this->memory)() > $this->options->memoryMb * 1024 * 1024) {
            return 'memory';
        }

        return null;
    }

    /** True when the rest of the current batch must be given back instead of sent. */
    public function interrupted(): bool
    {
        return $this->signal->requested();
    }
}
