<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopSignal;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Contracts\WakeupNotifier;
use Gajendrarahul\ReliableMessaging\Events\Worker\WorkerStarted;
use Gajendrarahul\ReliableMessaging\Events\Worker\WorkerStopping;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingWakeupNotifier;
use PHPUnit\Framework\Attributes\DataProvider;

final class OutboxWorkerTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_it_delivers_everything_then_stops_when_empty(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->pending($db, 25);

        $summary = $this->work();

        self::assertSame(['empty', 25, ['delivered' => 25]], [$summary->reason, $summary->processed, $summary->results]);
        self::assertSame(25, $db->table('outbox_deliveries')->where('status', 'delivered')->count());
        self::assertSame(25, $db->table('outbox_messages')->where('status', 'completed')->count());
        self::assertCount(25, $this->transport->requests());
        self::assertCount(1, $this->published(WorkerStarted::class));
        self::assertSame('empty', $this->published(WorkerStopping::class)[0]->reason);
    }

    #[DataProvider('engines')]
    public function test_max_jobs_is_never_overshot(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->pending($db, 10);

        $summary = $this->work(new WorkerOptions(batch: 3, maxJobs: 4, memoryMb: 4096));

        self::assertSame(['max_jobs', 4], [$summary->reason, $summary->processed]);
        self::assertSame(6, $db->table('outbox_deliveries')->where('status', 'pending')->count());
    }

    #[DataProvider('engines')]
    public function test_once_handles_a_single_batch(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->pending($db, 5);

        $summary = $this->work(new WorkerOptions(batch: 2, memoryMb: 4096, once: true));

        self::assertSame(['once', 2], [$summary->reason, $summary->processed]);
    }

    #[DataProvider('engines')]
    public function test_it_recovers_expired_leases_before_claiming(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $this->claim(1, 'dead-worker');
        $this->expireLease($db, $id);

        $this->work();

        self::assertSame('delivered', $this->delivery($db, $id)['status']);
    }

    #[DataProvider('engines')]
    public function test_a_recovery_interval_of_zero_turns_inline_recovery_off(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $this->claim(1, 'dead-worker');
        $this->expireLease($db, $id);

        $this->work(new WorkerOptions(memoryMb: 4096, stopWhenEmpty: true, recoveryIntervalSeconds: 0));

        self::assertSame('in_flight', $this->delivery($db, $id)['status']);
    }

    #[DataProvider('engines')]
    public function test_while_idle_it_waits_longer_each_time_and_starts_over_when_woken(string $server): void
    {
        $this->dispatchDatabase($server);
        $stop = new StopSignal;
        $wakeup = new RecordingWakeupNotifier;
        $wakeup->onWait = static function () use ($wakeup, $stop): ?string {
            if (count($wakeup->waits) === 6) {
                $stop->request();
            }

            return count($wakeup->waits) === 4 ? 'default' : null;
        };
        $this->application()->instance(WakeupNotifier::class, $wakeup);

        $summary = $this->work(new WorkerOptions(sleepMinMs: 100, sleepMaxMs: 350, memoryMb: 4096), $stop);

        self::assertSame('signal', $summary->reason);
        self::assertSame([100, 200, 350, 350, 100, 200], array_column($wakeup->waits, 1));
    }

    /** The connection comes back by itself after an idle disconnect. */
    #[DataProvider('engines')]
    public function test_it_reconnects_after_closing_an_idle_connection(string $server): void
    {
        config()->set('reliable-messaging.delivery.idle_disconnect_seconds', 1);
        $db = $this->dispatchDatabase($server);
        $stop = new StopSignal;
        $wakeup = new RecordingWakeupNotifier;
        $delivery = null;
        $wakeup->onWait = function () use ($wakeup, $stop, $db, &$delivery): null {
            if (count($wakeup->waits) === 1) {
                usleep(1_100_000);
            } elseif (count($wakeup->waits) === 2) {
                // The worker has just closed its connection.
                [$delivery] = $this->pending($db);
            } else {
                $stop->request();
            }

            return null;
        };
        $this->application()->instance(WakeupNotifier::class, $wakeup);

        $this->work(new WorkerOptions(memoryMb: 4096), $stop);

        self::assertIsString($delivery);
        self::assertSame('delivered', $this->delivery($db, $delivery)['status']);
    }
}
