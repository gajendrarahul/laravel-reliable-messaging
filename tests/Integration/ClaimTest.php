<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;

final class ClaimTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_due_deliveries_are_claimed_oldest_first_up_to_the_batch_size(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$third] = $this->pending($db, 1, ['available_at' => '2026-01-01 00:00:03']);
        [$first] = $this->pending($db, 1, ['available_at' => '2026-01-01 00:00:01']);
        [$second] = $this->pending($db, 1, ['available_at' => '2026-01-01 00:00:02']);
        $this->pending($db, 1, ['available_at' => '2099-01-01 00:00:00']);
        $this->pending($db, 1, ['status' => 'delivered']);
        $this->pending($db, 1, ['status' => 'dead_lettered']);
        $this->pending($db, 1, ['status' => 'cancelled']);

        self::assertSame([$first, $second], $this->ids($this->claim(2)->deliveries));
        self::assertSame([$third], $this->ids($this->claim(2)->deliveries));
        self::assertSame([], $this->claim(2)->deliveries);
    }

    #[DataProvider('engines')]
    public function test_a_claim_leases_the_rows_without_using_an_attempt(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);

        $batch = $this->claim(10, 'host:1:abcd');

        $row = $this->delivery($db, $id);
        self::assertSame('in_flight', $row['status']);
        self::assertSame($batch->lease->value, $row['lease_token']);
        self::assertSame('host:1:abcd', $row['leased_by']);
        self::assertSame(60.0, round($this->seconds($row['lease_expires_at']) - $this->seconds($row['claimed_at'])));
        self::assertNull($row['attempt_started_at']);
        self::assertEquals(0, $row['attempt_count']);
        self::assertFalse($batch->deliveries[0]->attemptStarted);
    }

    #[DataProvider('engines')]
    public function test_each_claim_gets_its_own_lease_token(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->pending($db, 2);

        self::assertNotSame($this->claim(1)->lease->value, $this->claim(1)->lease->value);
    }

    /** postgresql-strategy: one statement. mysql-strategy: three. */
    #[DataProvider('engines')]
    public function test_a_claim_stays_within_its_statement_budget(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->pending($db, 3);
        $statements = 0;
        $db->listen(function (QueryExecuted $query) use (&$statements): void {
            if (str_contains($query->sql, 'outbox_deliveries') && ! str_contains($query->sql, 'pg_index') && ! str_contains($query->sql, 'information_schema')) {
                $statements++;
            }
        });

        $this->claim();

        self::assertSame(str_starts_with($server, 'pgsql') ? 1 : 3, $statements);
    }

    /**
     * @param  list<LeasedDelivery>  $deliveries
     * @return list<string>
     */
    private function ids(array $deliveries): array
    {
        return array_map(static fn (LeasedDelivery $delivery): string => $delivery->id->value, $deliveries);
    }
}
