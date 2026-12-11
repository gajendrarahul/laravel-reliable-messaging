<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Without its index a claim would scan, and lock, the whole table. This plans
 * the real statement against a table that is mostly history.
 *
 * LRM_EXPLAIN_ROWS sets the number of delivered rows (default 20000;
 * postgresql-strategy describes 1000000).
 */
final class ClaimExplainTest extends DispatchTestCase
{
    private const PENDING = 200;

    #[DataProvider('engines')]
    public function test_the_claim_reads_through_the_claim_index(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->bulk($db, (int) (getenv('LRM_EXPLAIN_ROWS') ?: 20_000), $endpoint, 'delivered');
        $this->bulk($db, self::PENDING, $endpoint);
        $postgres = str_starts_with($server, 'pgsql');
        $db->statement($postgres ? 'ANALYZE outbox_deliveries' : 'ANALYZE TABLE outbox_deliveries');

        $claim = null;
        $db->listen(function (QueryExecuted $query) use (&$claim): void {
            if ($claim === null && str_contains($query->sql, 'SKIP LOCKED') && str_contains($query->sql, "status = 'pending'")) {
                $claim = $query;
            }
        });
        self::assertCount(10, $this->claim(10)->deliveries);
        self::assertInstanceOf(QueryExecuted::class, $claim);

        $explain = ($postgres ? 'EXPLAIN (FORMAT JSON) ' : 'EXPLAIN FORMAT=JSON ').$claim->sql;
        $row = array_values((array) $db->selectOne($explain, $claim->bindings));
        $plan = $this->text($row[0] ?? null);

        self::assertStringContainsString('ix_deliveries_claim', $plan);

        if ($postgres) {
            self::assertStringNotContainsString('Seq Scan', $plan);
        } else {
            // MySQL 8.4 and 9 describe the same plan with different JSON.
            self::assertMatchesRegularExpression('/"(key|index_name)": "ix_deliveries_claim"/', $plan);
            self::assertStringNotContainsString('"using_filesort": true', $plan);
            self::assertStringNotContainsString('"access_type": "sort"', $plan);
        }
    }
}
