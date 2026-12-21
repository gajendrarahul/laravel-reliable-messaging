<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\ChaosFleet;
use Gajendrarahul\ReliableMessaging\Tests\Support\DeadlockCounter;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * C7 (docs/testing/concurrency-testing.md): twelve processes record, deliver, recover and replay at
 * the same time, and the database server reports no deadlock while they do. The lock order of
 * docs/database (delivery, attempt, circuit breaker, message) is what is being tested.
 *
 * The run is short by default. LRM_TEST_SOAK_SECONDS=600 is the ten minutes of C7.
 */
#[Group('slow')]
#[RequiresPhpExtension('posix')]
#[RequiresPhpExtension('pcntl')]
final class DeadlockSoakTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_recording_delivering_recovering_and_replaying_together_cause_no_deadlock(string $server): void
    {
        $seconds = (int) (getenv('LRM_TEST_SOAK_SECONDS') ?: 25);
        $seed = (int) (getenv('LRM_TEST_SEED') ?: random_int(1, 1_000_000));
        $note = "seed {$seed}";
        $db = $this->dispatchDatabase($server);

        for ($i = 0; $i < 3; $i++) {
            $this->insertEndpoint($db);
        }

        $config = [
            'delivery.lease_seconds' => 6,
            'delivery.lease_safety_margin' => 1,
            'http.timeout_seconds' => 3,
            'http.connect_timeout_seconds' => 1,
            'retry.initial_delay_seconds' => 1,
            'retry.max_delay_seconds' => 3,
            'circuit_breaker.open_seconds' => 2,
            'circuit_breaker.max_open_seconds' => 4,
        ];
        $options = ['seed' => $seed, 'sendMs' => 20, 'config' => $config];
        $roles = [
            'recorders' => new ChaosFleet($server, $options, 4, 'soak-record'),
            'workers' => new ChaosFleet($server, $options, 4, 'chaos'),
            'recoverers' => new ChaosFleet($server, $options, 2, 'soak-recover'),
            'replayers' => new ChaosFleet($server, $options, 2, 'soak-replay'),
        ];

        $before = DeadlockCounter::read($db, $server);

        foreach ($roles as $fleet) {
            $fleet->topUp();
        }

        // Monotonic, not microtime(): a host that sleeps mid-run steps the wall clock forward, and every
        // deadline here would pass at once.
        $until = $this->monotonic() + $seconds;

        while ($this->monotonic() < $until) {
            sleep(1);

            foreach ($roles as $fleet) {
                // A process that ends on its own is a failure, and is reported below. Not restarted.
                self::assertSame([], $fleet->unexpectedExits(), "{$note}: a process ended during the run");
            }
        }

        // Writers stop first. The workers carry on until everything that can be delivered has been.
        $roles['recorders']->stop();
        $roles['replayers']->stop();
        $roles['recoverers']->stop();
        // The backlog at this point depends on how long the run was, so the wait is not a fixed time: it
        // lasts while the backlog keeps shrinking, and gives up when it has not shrunk for a minute.
        $open = static fn (): int => $db->table('outbox_deliveries')->whereNotIn('status', ['delivered', 'dead_lettered'])->count();
        $backlog = $open();
        $atStop = $backlog;
        $lastProgress = $this->monotonic();
        $drainStarted = $lastProgress;

        while ($backlog > 0 && $this->monotonic() - $lastProgress < 60 && $this->monotonic() - $drainStarted < 1800) {
            sleep(1);
            $now = $open();

            if ($now < $backlog) {
                $lastProgress = $this->monotonic();
            }

            $backlog = $now;
        }

        $drainNote = sprintf('%s: %d not finished when the writers stopped, %d after %d s', $note, $atStop, $backlog, (int) ($this->monotonic() - $drainStarted));

        $roles['workers']->stop();
        $after = DeadlockCounter::read($db, $server);

        foreach ($roles as $name => $fleet) {
            self::assertSame([], $fleet->unexpectedExits(), "{$note}: {$name} ended on their own");
        }

        $messages = $db->table('outbox_messages')->count();
        self::assertGreaterThan(50, $messages, "{$note}: too little was recorded to mean anything");
        self::assertSame($messages * 3, $db->table('outbox_deliveries')->count(), "{$note}: every message has a delivery for each endpoint");
        self::assertSame([], $db->table('outbox_deliveries')->whereNotIn('status', ['delivered', 'dead_lettered'])->pluck('status')->all(), $drainNote.': the system drained');
        self::assertSame(0, $db->table('outbox_deliveries')->whereColumn('attempt_count', '>', 'max_attempts')->count(), $note);
        self::assertSame($before, $after, "{$note}: the server detected a deadlock");
    }

    private function monotonic(): float
    {
        return hrtime(true) / 1e9;
    }
}
