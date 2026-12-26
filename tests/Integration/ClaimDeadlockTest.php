<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** A claim that the server cancels because of a deadlock is tried again. The error is simulated. */
final class ClaimDeadlockTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_a_claim_cancelled_by_a_deadlock_is_tried_again(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->pending($db, 3);
        $cancelled = $this->cancelClaims($db, 4, '40001');

        $batch = $this->claim();

        self::assertCount(3, $batch->deliveries);
        self::assertSame(4, $cancelled->count);
        self::assertSame(0, $db->transactionLevel());
        self::assertSame(3, $db->table('outbox_deliveries')->where('status', 'in_flight')->where('lease_token', $batch->deliveries[0]->lease->value)->count());
    }

    #[DataProvider('engines')]
    public function test_it_gives_up_after_five_deadlocks_and_leases_nothing(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->pending($db);
        $cancelled = $this->cancelClaims($db, 100, '40001');

        try {
            $this->claim();
            self::fail('The deadlock was hidden.');
        } catch (\PDOException) {
            self::assertSame(5, $cancelled->count);
        }

        self::assertSame(0, $db->transactionLevel());
        self::assertSame(1, $db->table('outbox_deliveries')->where('status', 'pending')->count());
    }

    #[DataProvider('engines')]
    public function test_any_other_error_is_not_retried(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->pending($db);
        $cancelled = $this->cancelClaims($db, 100, '42000');

        try {
            $this->claim();
            self::fail('The error was hidden.');
        } catch (\PDOException) {
            self::assertSame(1, $cancelled->count);
        }
    }

    /**
     * Fails the statement that leases the rows, the first $times times.
     *
     * @return object{count: int}
     */
    private function cancelClaims(Connection $db, int $times, string $state): object
    {
        $cancelled = new class
        {
            public int $count = 0;
        };

        $db->beforeExecuting(static function (string $sql) use ($cancelled, $times, $state): void {
            if ($cancelled->count < $times && preg_match('/UPDATE\s+\S*outbox_deliveries\b.*in_flight/s', $sql) === 1) {
                $cancelled->count++;
                $error = new \PDOException('simulated');
                $error->errorInfo = [$state, null, 'simulated'];

                throw $error;
            }
        });

        return $cancelled;
    }
}
