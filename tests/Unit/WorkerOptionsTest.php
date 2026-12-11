<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerIdentity;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkerOptionsTest extends TestCase
{
    public function test_the_defaults_match_the_documented_command(): void
    {
        $options = new WorkerOptions;

        self::assertSame(
            [10, 250, 5000, 0, 0, 128, 30],
            [$options->batch, $options->sleepMinMs, $options->sleepMaxMs, $options->maxJobs, $options->maxTimeSeconds, $options->memoryMb, $options->recoveryIntervalSeconds],
        );
        self::assertSame(10, $options->toArray()['batch']);
    }

    /**
     * @return array<string, array{\Closure(): WorkerOptions}>
     */
    public static function invalid(): array
    {
        return [
            'no batch' => [static fn () => new WorkerOptions(batch: 0)],
            'batch too large' => [static fn () => new WorkerOptions(batch: 501)],
            'no sleep' => [static fn () => new WorkerOptions(sleepMinMs: 0)],
            'maximum below minimum' => [static fn () => new WorkerOptions(sleepMinMs: 500, sleepMaxMs: 499)],
            'negative jobs' => [static fn () => new WorkerOptions(maxJobs: -1)],
            'negative time' => [static fn () => new WorkerOptions(maxTimeSeconds: -1)],
            'no memory' => [static fn () => new WorkerOptions(memoryMb: 0)],
            'negative recovery interval' => [static fn () => new WorkerOptions(recoveryIntervalSeconds: -1)],
            'negative retry limit' => [static fn () => new WorkerOptions(dbRetryLimit: -1)],
            'name with spaces' => [static fn () => new WorkerOptions(name: 'a b')],
            'name too long' => [static fn () => new WorkerOptions(name: str_repeat('a', 41))],
            'shard out of range' => [static fn () => new WorkerOptions(shard: 2, shardCount: 2)],
            'no shards' => [static fn () => new WorkerOptions(shardCount: 0)],
        ];
    }

    /**
     * @param  \Closure(): WorkerOptions  $make
     */
    #[DataProvider('invalid')]
    public function test_an_impossible_value_is_rejected(\Closure $make): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $make();
    }

    public function test_every_worker_gets_its_own_id_that_fits_its_column(): void
    {
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9._-]+:\d+:[0-9a-f]{8}\z/', WorkerIdentity::generate());
        self::assertStringEndsWith(':billing', WorkerIdentity::generate('billing'));
        self::assertNotSame(WorkerIdentity::generate(), WorkerIdentity::generate());
        self::assertLessThanOrEqual(150, strlen(WorkerIdentity::generate(str_repeat('n', 40))));
    }
}
