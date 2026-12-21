<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Tests\Support\ChaosFleet;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * S2 and FI-10 (docs/testing/failure-injection.md): four worker processes serve a backlog while one of
 * them is killed with SIGKILL every few seconds, and the endpoint answers at random with 2xx, 5xx, 429,
 * 400 and timeouts. Once the killing stops and the system drains, nothing is left half way, no delivery
 * was tried more often than its budget allows (S4), the attempt history has no gap or duplicate, and
 * every delivery that is recorded as delivered was in fact sent.
 *
 * The run is short by default. LRM_TEST_CHAOS_SECONDS=900 is the 15 minutes of S2 (then a process is
 * killed every 2 to 10 seconds, otherwise every 1 to 4). LRM_TEST_CHAOS_DELIVERIES sets the backlog
 * (default 1,200, and a few more arrive with every kill) and LRM_TEST_SEED repeats a run.
 */
#[Group('slow')]
#[RequiresPhpExtension('posix')]
#[RequiresPhpExtension('pcntl')]
final class ChaosTest extends DispatchTestCase
{
    private const MAX_ATTEMPTS = 6;

    #[DataProvider('engines')]
    public function test_a_fleet_that_is_killed_at_random_drains_and_every_invariant_holds(string $server): void
    {
        $seconds = (int) (getenv('LRM_TEST_CHAOS_SECONDS') ?: 40);
        $deliveries = (int) (getenv('LRM_TEST_CHAOS_DELIVERIES') ?: 1200);
        $seed = (int) (getenv('LRM_TEST_SEED') ?: random_int(1, 1_000_000));
        [$shortest, $longest] = $seconds >= 300 ? [2, 10] : [1, 4];
        mt_srand($seed);
        $note = "seed {$seed}";

        $db = $this->dispatchDatabase($server);
        $endpoints = [];

        for ($i = 0; $i < 4; $i++) {
            $endpoints[] = $this->insertEndpoint($db);
        }

        // Pending deliveries, spread over the endpoints. The time of day is in the past, so all are due.
        $per = intdiv($deliveries, count($endpoints));

        foreach ($endpoints as $endpoint) {
            $this->pending($db, $per, ['max_attempts' => self::MAX_ATTEMPTS], $endpoint);
        }

        $fleet = new ChaosFleet($server, [
            'seed' => $seed,
            'sendMs' => 30,
            'batch' => 5,
            // A killed worker's leases run out in a few seconds, and retries come back quickly.
            'config' => [
                'delivery.lease_seconds' => 6,
                'delivery.lease_safety_margin' => 1,
                'http.timeout_seconds' => 3,
                'http.connect_timeout_seconds' => 1,
                'retry.initial_delay_seconds' => 1,
                'retry.max_delay_seconds' => 3,
                'retry.max_attempts' => self::MAX_ATTEMPTS,
                'circuit_breaker.open_seconds' => 2,
                'circuit_breaker.max_open_seconds' => 4,
            ],
        ], 4);

        $fleet->topUp();
        // Monotonic, not microtime(): a host that sleeps mid-run steps the wall clock forward, and every
        // deadline here would pass at once.
        $until = $this->monotonic() + $seconds;

        while ($this->monotonic() < $until) {
            usleep(mt_rand($shortest * 1000, $longest * 1000) * 1000);
            $fleet->killOne();
            $fleet->topUp();

            // New work keeps arriving while the fleet is being killed.
            foreach ($endpoints as $endpoint) {
                $this->pending($db, 5, ['max_attempts' => self::MAX_ATTEMPTS], $endpoint);
            }
        }

        $total = $db->table('outbox_deliveries')->count();

        // Killing stops. The fleet carries on until nothing is left to do.
        $drained = false;
        $deadline = $this->monotonic() + 240;

        while ($this->monotonic() < $deadline) {
            $fleet->topUp();

            if ($this->unfinished($db) === 0) {
                $drained = true;

                break;
            }

            sleep(1);
        }

        $fleet->stop();

        self::assertGreaterThan(0, $fleet->kills(), "{$note}: nothing was killed");
        self::assertSame([], $fleet->unexpectedExits(), "{$note}: a process ended on its own");
        self::assertTrue($drained, "{$note}: {$this->unfinished($db)} of {$total} deliveries were still not finished after the fleet ran undisturbed for 240 seconds");
        $this->assertInvariants($db, $total, $fleet, $note);
    }

    private function unfinished(Connection $db): int
    {
        return $db->table('outbox_deliveries')->whereNotIn('status', ['delivered', 'dead_lettered', 'cancelled'])->count();
    }

    private function assertInvariants(Connection $db, int $total, ChaosFleet $fleet, string $note): void
    {
        $statuses = $db->table('outbox_deliveries')->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->all();
        self::assertSame($total, array_sum(array_map(static fn (mixed $n): int => is_numeric($n) ? (int) $n : 0, $statuses)), "{$note}: no delivery was lost");
        self::assertSame([], array_diff(array_keys($statuses), ['delivered', 'dead_lettered']), "{$note}: only terminal states are left");
        self::assertSame(0, $db->table('outbox_deliveries')->whereNotNull('lease_token')->count(), "{$note}: a finished delivery still holds a lease");

        // Messages settled: each has one delivery here, so a message is completed or dead-lettered with it.
        self::assertSame(
            0,
            $db->table('outbox_messages')->whereNotIn('status', ['completed', 'dead_lettered'])->count(),
            "{$note}: a message was not settled",
        );
        self::assertSame(
            0,
            $db->table('outbox_deliveries as d')->join('outbox_messages as m', 'm.id', '=', 'd.message_id')
                ->whereRaw("(d.status = 'delivered') <> (m.status = 'completed')")->count(),
            "{$note}: a message's status does not match its delivery",
        );

        // S4: the budget. An abandoned attempt uses one, so every attempt row counts.
        self::assertSame(
            0,
            $db->table('outbox_deliveries')->whereColumn('attempt_count', '>', 'max_attempts')->count(),
            "{$note}: a delivery was tried more often than its budget",
        );

        $perDelivery = [];

        foreach ($db->table('outbox_attempts')->orderBy('delivery_id')->orderBy('attempt_number')->get(['delivery_id', 'attempt_number', 'outcome']) as $row) {
            $perDelivery[$this->text($row->delivery_id)][] = [(int) $row->attempt_number, $this->text($row->outcome)];
        }

        $deliveredIds = array_map($this->text(...), $db->table('outbox_deliveries')->where('status', 'delivered')->pluck('id')->all());
        $sent = $fleet->sent();

        foreach ($db->table('outbox_deliveries')->get(['id', 'status', 'attempt_count', 'max_attempts']) as $delivery) {
            $id = $this->text($delivery->id);
            $attempts = $perDelivery[$id] ?? [];
            $numbers = array_column($attempts, 0);

            self::assertLessThanOrEqual((int) $delivery->max_attempts, count($attempts), "{$note}: {$id} has more attempt rows than its budget");
            self::assertSame(range(1, count($attempts)), $numbers, "{$note}: {$id} has a gap or a duplicate in its attempt numbers");
            self::assertSame(
                $delivery->status === 'delivered' ? 1 : 0,
                count(array_filter($attempts, static fn (array $attempt): bool => $attempt[1] === 'delivered')),
                "{$note}: {$id} has the wrong number of delivered attempts",
            );
        }

        // At least once: whatever is recorded as delivered really reached the endpoint.
        foreach ($deliveredIds as $id) {
            self::assertArrayHasKey($id, $sent, "{$note}: {$id} is delivered but was never sent");
        }

        self::assertGreaterThan(0, count($deliveredIds), "{$note}: nothing was delivered at all");
    }

    private function monotonic(): float
    {
        return hrtime(true) / 1e9;
    }
}
