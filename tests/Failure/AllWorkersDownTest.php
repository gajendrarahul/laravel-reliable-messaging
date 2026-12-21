<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * FI-9 (docs/testing/failure-injection.md): every worker is killed and stays down for longer than the
 * lease. Only the scheduler's `outbox:recover-expired` runs. The leases are recovered, the health
 * command shows a WARNING while they are not, and it clears once they are.
 */
#[RequiresPhpExtension('posix')]
final class AllWorkersDownTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_fi9_the_scheduler_alone_recovers_what_dead_workers_left(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $ids = $this->pending($db, 6, ['available_at' => gmdate('Y-m-d H:i:s', time() - 5)]);

        // Three workers claim and begin an attempt, and die with the request half sent.
        foreach (WorkerProcesses::run(3, 'work', $server, '{"die":"send","batch":2}') as $result) {
            self::assertArrayNotHasKey('processed', $result, 'the worker should have been killed');
        }

        self::assertCount(0, $db->table('outbox_deliveries')->where('status', 'delivered')->get());
        self::assertGreaterThan(0, $db->table('outbox_deliveries')->where('status', 'in_flight')->count());

        // Down for longer than the lease and the time recovery is given.
        $db->table('outbox_deliveries')->where('status', 'in_flight')->update(['lease_expires_at' => gmdate('Y-m-d H:i:s', time() - 3600)]);

        [$exit, $output] = $this->command('messaging:health', ['--json' => true]);
        self::assertSame(1, $exit, $output);
        $report = json_decode($output, true);
        self::assertIsArray($report);
        self::assertStringContainsString('"outbox.expired_leases","status":"WARNING"', str_replace(' ', '', $output));

        // The scheduler's job, and nothing else is running.
        [$exit, $output] = $this->command('outbox:recover-expired', ['--all-tenants' => true]);
        self::assertSame(0, $exit, $output);

        [$exit, $output] = $this->command('messaging:health', ['--json' => true]);
        self::assertSame(0, $exit, 'the warning clears once the leases are recovered: '.$output);
        self::assertSame(0, $db->table('outbox_deliveries')->where('status', 'in_flight')->count());

        // What was in flight is retried: abandoned attempts are on record, and a worker delivers everything.
        self::assertGreaterThan(0, $db->table('outbox_attempts')->where('outcome', 'abandoned')->count());
        $db->table('outbox_deliveries')->where('status', 'pending')->update(['available_at' => '2000-01-01 00:00:00']);
        $this->work();

        foreach ($ids as $id) {
            self::assertSame('delivered', $this->delivery($db, $id)['status']);
        }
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
