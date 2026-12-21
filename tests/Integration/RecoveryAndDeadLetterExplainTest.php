<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\DeadLetters\DeadLetterManager;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The plans of the recovery and the dead-letter queries (docs/testing/performance-testing.md, "Procedure"
 * step 3), on a table that is mostly history: a regression here means a full scan of a table of millions
 * of rows by a job that runs every minute. ClaimExplainTest does the same for the claim.
 *
 * LRM_EXPLAIN_ROWS sets the number of delivered rows (default 20000).
 */
final class RecoveryAndDeadLetterExplainTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_recovery_reads_through_the_lease_index(string $server): void
    {
        $db = $this->tableOfHistory($server);
        $this->pending($db, 5);
        $this->claim(5);
        $db->table('outbox_deliveries')->where('status', 'in_flight')->update(['lease_expires_at' => '2000-01-01 00:00:00']);

        $queries = $this->queries($db, fn () => $this->recover(new RecoveryRequest(100)));
        $select = $this->find($queries, 'lease_expires_at <');

        $plan = $this->plan($db, $select);
        self::assertStringContainsString('ix_deliveries_lease', $plan);
        $this->assertNoScan($server, $plan, 'ix_deliveries_lease');
    }

    #[DataProvider('engines')]
    public function test_the_dead_letter_listing_reads_through_the_dead_letter_index(string $server): void
    {
        $db = $this->tableOfHistory($server);

        for ($i = 0; $i < 50; $i++) {
            $message = $this->insertMessage($db, ['status' => 'dead_lettered']);
            $this->insertDelivery($db, $message, $this->insertEndpoint($db), ['status' => 'dead_lettered', 'dead_lettered_at' => '2026-02-01 00:00:00', 'last_failure_class' => 'transient', 'last_failure_code' => 'http_503']);
        }

        $this->analyze($db);
        $manager = $this->application()->make(DeadLetterManager::class);
        $queries = $this->queries($db, fn () => $manager->outbound(new TenantContext('default', 'lrm'), null, 20));
        $select = $this->find($queries, 'dead_lettered');

        $plan = $this->plan($db, $select);
        // Whatever else the listing joins, the deliveries are never read by a scan of the whole table.
        // PostgreSQL reads the dead letters in order through ix_deliveries_dlq. MySQL 8.4 reads them by
        // status through ix_deliveries_claim and sorts them, which costs only what the dead letters cost.
        $this->assertDeliveriesNotScanned($server, $plan);

        if (str_starts_with($server, 'pgsql')) {
            self::assertStringContainsString('ix_deliveries_dlq', $plan);
        }
    }

    private function tableOfHistory(string $server): Connection
    {
        $db = $this->dispatchDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->bulk($db, (int) (getenv('LRM_EXPLAIN_ROWS') ?: 20_000), $endpoint, 'delivered');
        $this->bulk($db, 200, $endpoint);
        $this->analyze($db);

        return $db;
    }

    private function analyze(Connection $db): void
    {
        $db->statement($db->getDriverName() === 'pgsql' ? 'ANALYZE outbox_deliveries' : 'ANALYZE TABLE outbox_deliveries');
    }

    /**
     * @return list<QueryExecuted>
     */
    private function queries(Connection $db, callable $run): array
    {
        $queries = [];
        $db->listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query;
        });
        $run();

        return $queries;
    }

    /**
     * @param  list<QueryExecuted>  $queries
     */
    private function find(array $queries, string $fragment): QueryExecuted
    {
        foreach ($queries as $query) {
            if (str_contains($query->sql, 'outbox_deliveries') && str_contains($query->sql, $fragment) && preg_match('/^\s*select/i', $query->sql) === 1) {
                return $query;
            }
        }

        self::fail("No query on outbox_deliveries with \"{$fragment}\" was issued.");
    }

    private function plan(Connection $db, QueryExecuted $query): string
    {
        $explain = ($db->getDriverName() === 'pgsql' ? 'EXPLAIN (FORMAT JSON) ' : 'EXPLAIN FORMAT=JSON ').$query->sql;

        return $this->text(array_values((array) $db->selectOne($explain, $query->bindings))[0] ?? null);
    }

    private function assertDeliveriesNotScanned(string $server, string $plan): void
    {
        $decoded = json_decode($plan, true);
        self::assertIsArray($decoded);
        $scans = [];
        $walk = static function (mixed $node) use (&$walk, &$scans, $server): void {
            if (! is_array($node)) {
                return;
            }

            if (str_starts_with($server, 'pgsql') && ($node['Relation Name'] ?? null) === 'outbox_deliveries') {
                $scans[] = is_string($node['Node Type'] ?? null) ? $node['Node Type'] : '';
            }

            // MySQL 8.4 names the table by its alias ("table_name": "d"); 9.x answers in format 2 by default, where
            // "alias" is "d" and "table_name" is the real table.
            if (str_starts_with($server, 'mysql') && (($node['table_name'] ?? null) === 'd' || ($node['alias'] ?? null) === 'd')) {
                $scans[] = is_string($node['access_type'] ?? null) ? $node['access_type'] : '';
            }

            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($decoded);

        self::assertNotSame([], $scans, 'the plan does not mention the deliveries table');
        self::assertNotContains('Seq Scan', $scans);
        self::assertNotContains('ALL', $scans);
        // The same full scan in MySQL's format 2.
        self::assertNotContains('table', $scans);
    }

    private function assertNoScan(string $server, string $plan, string $index): void
    {
        if (str_starts_with($server, 'pgsql')) {
            self::assertStringNotContainsString('Seq Scan', $plan);

            return;
        }

        self::assertMatchesRegularExpression('/"(key|index_name)": "'.$index.'"/', $plan);
        self::assertStringNotContainsString('"access_type": "ALL"', $plan);
        self::assertStringNotContainsString('"access_type": "table"', $plan);
    }
}
