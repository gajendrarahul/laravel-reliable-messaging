<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\DeadLetterTestCase;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Operational runbook, "Replaying a large backlog" (S18): the five steps, in order, with the commands
 * as the runbook gives them. The test fails if the runbook and the commands drift apart.
 */
final class RunbookReplayRehearsalTest extends DeadLetterTestCase
{
    #[DataProvider('engines')]
    public function test_the_steps_of_replaying_a_large_backlog_work_as_written(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $ids = $this->deadLetters($db, 30);

        // 2. Look before changing anything.
        [$exit, $output] = $this->command('outbox:retry-dead-letters', ['--reason' => 'receiver restored', '--dry-run' => true]);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('30 deliveries selected', $output);
        self::assertSame(30, $db->table('outbox_deliveries')->where('status', 'dead_lettered')->count());

        // 3. Replay a few and watch them succeed.
        [$exit, $output] = $this->command('outbox:retry-dead-letters', ['--reason' => 'receiver restored', '--limit' => 10, '--force' => true]);
        self::assertSame(0, $exit, $output);
        self::assertSame(20, $db->table('outbox_deliveries')->where('status', 'dead_lettered')->count());
        $this->work();
        self::assertSame(10, $db->table('outbox_deliveries')->where('status', 'delivered')->count());

        // 4. Replay the rest, spread out so the receiver is not flooded.
        [$exit, $output] = $this->command('outbox:retry-dead-letters', ['--reason' => 'receiver restored', '--spread' => 100, '--force' => true]);
        self::assertSame(0, $exit, $output);
        self::assertSame(0, $db->table('outbox_deliveries')->where('status', 'dead_lettered')->count());
        $due = $db->table('outbox_deliveries')->where('status', 'pending')->pluck('available_at')->map(fn (mixed $at): float => $this->seconds($at))->sort()->values()->all();
        self::assertCount(20, $due);
        self::assertGreaterThan(80.0, $due[19] - $due[0], 'they are due over about the 100 seconds asked for');
        $this->work();
        self::assertLessThan(20, $db->table('outbox_deliveries')->where('status', 'delivered')->count() - 10, 'a worker started now finds only the ones already due');

        // 5. Repeat until nothing matches.
        [$exit, $output] = $this->command('outbox:retry-dead-letters', ['--reason' => 'receiver restored', '--dry-run' => true]);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('No dead letters match.', $output);
        self::assertCount(30, $ids);
        // Each replay is on the record.
        self::assertGreaterThanOrEqual(2, $db->table('messaging_audit_log')->count());
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{int, string}
     */
    private function command(string $name, array $options): array
    {
        $kernel = $this->application()->make(Kernel::class);

        return [$kernel->call($name, $options), $kernel->output()];
    }
}
