<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopConditions;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopSignal;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Tests\Support\FrozenClock;
use PHPUnit\Framework\TestCase;

final class StopConditionsTest extends TestCase
{
    public function test_nothing_stops_a_worker_with_no_limits_reached(): void
    {
        self::assertNull($this->conditions(new WorkerOptions)->reason(1_000_000));
    }

    public function test_a_stop_request_wins_over_everything_and_interrupts_the_batch(): void
    {
        $signal = new StopSignal;
        $conditions = $this->conditions(new WorkerOptions(maxJobs: 1), $signal);
        self::assertFalse($conditions->interrupted());

        $signal->request();

        self::assertSame('signal', $conditions->reason(5));
        self::assertTrue($conditions->interrupted());
    }

    public function test_the_job_limit(): void
    {
        $conditions = $this->conditions(new WorkerOptions(maxJobs: 3));

        self::assertNull($conditions->reason(2));
        self::assertSame('max_jobs', $conditions->reason(3));
    }

    public function test_the_time_limit_is_measured_from_the_start(): void
    {
        $clock = new FrozenClock;
        $clock->advance(1000);
        $conditions = $this->conditions(new WorkerOptions(maxTimeSeconds: 60), clock: $clock);

        $clock->advance(59);
        self::assertNull($conditions->reason(0));
        $clock->advance(1);
        self::assertSame('max_time', $conditions->reason(0));
        self::assertFalse($conditions->interrupted(), 'A time limit lets the batch finish.');
    }

    public function test_the_memory_limit(): void
    {
        $bytes = 64 * 1024 * 1024;
        $conditions = new StopConditions(new WorkerOptions(memoryMb: 64), new StopSignal, new FrozenClock, function () use (&$bytes): int {
            return $bytes;
        });

        self::assertNull($conditions->reason(0));
        $bytes++;
        self::assertSame('memory', $conditions->reason(0));
    }

    private function conditions(WorkerOptions $options, ?StopSignal $signal = null, ?FrozenClock $clock = null): StopConditions
    {
        return new StopConditions($options, $signal ?? new StopSignal, $clock ?? new FrozenClock, static fn (): int => 0);
    }
}
