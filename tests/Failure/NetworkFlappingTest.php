<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Tests\Support\ChaosFleet;
use Gajendrarahul\ReliableMessaging\Tests\Support\HttpDeliveryTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\Receiver\Receiver;
use Gajendrarahul\ReliableMessaging\Tests\Support\UsesToxiproxy;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * FI-8 over a real network path (docs/testing/failure-injection.md): four worker processes send real HTTP
 * requests through Toxiproxy, which swallows every request for a few seconds, then lets them through for
 * a few seconds, and so on. The circuit opens and closes, and once the network stays up every delivery
 * ends within its attempts.
 *
 * The run is short by default. LRM_TEST_FLAP_SECONDS=600 is the ten minutes of FI-8, and LRM_TEST_SEED
 * repeats the timing of a run.
 */
#[Group('slow')]
#[RequiresPhpExtension('posix')]
#[RequiresPhpExtension('pcntl')]
final class NetworkFlappingTest extends HttpDeliveryTestCase
{
    use UsesToxiproxy;

    private const MAX_ATTEMPTS = 6;

    protected function tearDown(): void
    {
        $this->removeProxy();
        parent::tearDown();
    }

    #[DataProvider('engines')]
    public function test_a_network_that_goes_up_and_down_loses_nothing(string $server): void
    {
        $this->requireToxiproxy();
        $seconds = (int) (getenv('LRM_TEST_FLAP_SECONDS') ?: 20);
        $seed = (int) (getenv('LRM_TEST_SEED') ?: random_int(1, 1_000_000));
        mt_srand($seed);
        $note = "seed {$seed}";

        $db = $this->httpDatabase($server);
        $receiver = $this->plainReceiver();
        $port = $this->proxyTo($receiver->port);
        $endpoint = $this->insertEndpoint($db, [
            'url' => 'http://'.Receiver::HOST.":{$port}/hook", 'allow_insecure_http' => true, 'timeout_seconds' => 1,
        ]);
        $fleet = new ChaosFleet($server, [
            'batch' => 5,
            'config' => [
                'delivery.lease_seconds' => 8,
                'delivery.lease_safety_margin' => 1,
                'http.timeout_seconds' => 3,
                'http.connect_timeout_seconds' => 1,
                'retry.initial_delay_seconds' => 1,
                'retry.max_delay_seconds' => 3,
                'circuit_breaker.open_seconds' => 2,
                'circuit_breaker.max_open_seconds' => 4,
            ],
        ], 4, 'http-serve');
        $fleet->topUp();

        $circuit = [];
        $down = false;
        $flips = 0;
        // Monotonic: a host that sleeps mid-run must not end it.
        $flipAt = $this->monotonic() + 3;
        $workAt = 0.0;
        $until = $this->monotonic() + $seconds;

        while (($now = $this->monotonic()) < $until) {
            if ($now >= $flipAt) {
                $down ? $this->removeToxic('timeout') : $this->addToxic('timeout', 'upstream', ['timeout' => 0]);
                $down = ! $down;
                $flips++;
                $flipAt = $now + mt_rand(4000, 7000) / 1000;
            }

            if ($now >= $workAt) {
                $this->pending($db, 10, ['max_attempts' => self::MAX_ATTEMPTS], $endpoint);
                $workAt = $now + 1;
            }

            $circuit = $this->observe($db, $endpoint, $circuit);
            usleep(200_000);
        }

        if ($down) {
            $this->removeToxic('timeout');
        }

        $deadline = $this->monotonic() + 240;

        while (($left = $this->unfinished($db)) > 0 && $this->monotonic() < $deadline) {
            $circuit = $this->observe($db, $endpoint, $circuit);
            usleep(200_000);
        }

        $circuit = $this->observe($db, $endpoint, $circuit);
        $fleet->stop();

        self::assertSame([], $fleet->unexpectedExits(), "{$note}: a worker ended on its own");
        self::assertSame(0, $left, "{$note}: deliveries were still not finished 240 seconds after the network recovered");
        self::assertGreaterThan(1, $flips, $note);

        $opened = count(array_keys($circuit, 'open', true));
        self::assertGreaterThan(0, $opened, "{$note}: the circuit never opened");
        self::assertSame('closed', end($circuit), "{$note}: the circuit did not close again");

        $this->assertNothingLost($db, $receiver, $note);
    }

    /**
     * Notes each change of the circuit's state. An open circuit stays open for at least two seconds, so
     * looking five times a second misses none.
     *
     * @param  list<string>  $seen
     * @return list<string>
     */
    private function observe(Connection $db, string $endpoint, array $seen): array
    {
        $state = $db->table('outbox_circuit_breakers')->where('endpoint_id', $endpoint)->value('state');

        if (is_string($state) && $state !== end($seen)) {
            $seen[] = $state;
        }

        return $seen;
    }

    private function assertNothingLost(Connection $db, Receiver $receiver, string $note): void
    {
        $arrived = [];

        foreach ($receiver->requests() as $request) {
            $arrived[$request->headers['webhook-delivery-id'] ?? ''] = true;
        }

        $attempts = [];
        $failed = 0;

        foreach ($db->table('outbox_attempts')->orderBy('delivery_id')->orderBy('attempt_number')->get(['delivery_id', 'attempt_number', 'outcome', 'failure_class']) as $row) {
            $attempts[$this->text($row->delivery_id)][] = (int) $row->attempt_number;

            if ($row->outcome !== 'delivered') {
                $failed++;
                self::assertSame('transient', $row->failure_class, "{$note}: a network fault is always worth trying again");
            }
        }

        self::assertGreaterThan(0, $failed, "{$note}: no request was ever swallowed");
        $delivered = 0;

        foreach ($db->table('outbox_deliveries')->get(['id', 'status', 'attempt_count', 'lease_token']) as $row) {
            $id = $this->text($row->id);
            $count = (int) $row->attempt_count;
            self::assertNull($row->lease_token, "{$note}: {$id} still holds a lease");
            self::assertLessThanOrEqual(self::MAX_ATTEMPTS, $count, "{$note}: {$id} was tried too often");
            self::assertSame(range(1, $count), $attempts[$id] ?? [], "{$note}: {$id} has a gap or a duplicate in its attempts");

            if ($row->status === 'delivered') {
                $delivered++;
                self::assertArrayHasKey($id, $arrived, "{$note}: {$id} is delivered but never arrived");
            } else {
                self::assertSame(['dead_lettered', self::MAX_ATTEMPTS], [$row->status, $count], "{$note}: {$id} was given up early");
            }
        }

        self::assertGreaterThan(0, $delivered, "{$note}: nothing was delivered at all");
        self::assertSame(0, $db->table('outbox_messages')->whereNotIn('status', ['completed', 'dead_lettered'])->count(), "{$note}: a message was not settled");
    }

    private function unfinished(Connection $db): int
    {
        return $db->table('outbox_deliveries')->whereNotIn('status', ['delivered', 'dead_lettered'])->count();
    }

    private function monotonic(): float
    {
        return hrtime(true) / 1e9;
    }
}
