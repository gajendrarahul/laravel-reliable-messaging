<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;

/** FI-4: the database drops the connection in the middle of a claim. */
final class LostConnectionDuringClaimTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_the_worker_reconnects_and_nothing_is_lost(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $ids = $this->pending($db, 3);
        $admin = $this->defineConnection('admin', TestServers::connection($server));
        $postgres = str_starts_with($server, 'pgsql');
        $backend = $db->scalar($postgres ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()');
        self::assertIsInt($backend);
        $killed = false;
        $db->listen(function (QueryExecuted $query) use ($db, $admin, $postgres, $backend, &$killed): void {
            if (! $killed && $query->connectionName === 'lrm' && $db->transactionLevel() > 0 && str_contains($query->sql, 'SKIP LOCKED')) {
                $killed = true;
                $admin->statement($postgres ? "SELECT pg_terminate_backend({$backend})" : "KILL {$backend}");
                usleep(100_000);
            }
        });

        $summary = $this->work();

        self::assertTrue($killed);
        self::assertContains('error messaging.worker.database_unreachable', $this->logger->lines);
        self::assertSame(['empty', 3], [$summary->reason, $summary->processed]);

        foreach ($ids as $id) {
            $row = $this->delivery($db, $id);
            self::assertSame('delivered', $row['status']);
            self::assertEquals(1, $row['attempt_count'], 'The interrupted claim used no attempt.');
        }
    }
}
