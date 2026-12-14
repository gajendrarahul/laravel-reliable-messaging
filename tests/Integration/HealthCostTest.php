<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The health command on big tables. Its queries read indexes and have limits,
 * so a table of a million finished rows must not slow it down.
 *
 * Seeding a million rows takes minutes, so a normal run uses 100,000. The full
 * measurement is LRM_TEST_HEALTH_ROWS=1000000 (the nightly job and the release
 * check). LRM_TEST_HEALTH_TIMES=/path appends the measured times to a file.
 */
#[Group('slow')]
final class HealthCostTest extends CircuitTestCase
{
    private const DEFAULT_ROWS = 100_000;

    #[DataProvider('engines')]
    public function test_every_check_stays_under_a_second_on_a_big_table(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $rows = (int) (getenv('LRM_TEST_HEALTH_ROWS') ?: self::DEFAULT_ROWS);
        $endpoint = $this->insertEndpoint($db);
        $this->seedFinished($db, $rows, $endpoint);
        // Some real work among the history.
        $this->pending($db, 20, ['available_at' => gmdate('Y-m-d H:i:s', time() - 400)], $endpoint);
        $this->bulk($db, 5, $endpoint, 'dead_lettered');
        $this->openCircuit($db, $endpoint, nextProbeIn: 300);
        self::assertGreaterThanOrEqual($rows, $db->table('outbox_deliveries')->count());

        $kernel = $this->application()->make(Kernel::class);
        // The first call opens connections and loads classes: it is not what is measured.
        $kernel->call('messaging:health', ['--json' => true]);

        $times = [];

        for ($i = 0; $i < 3; $i++) {
            $started = hrtime(true);
            $exit = $kernel->call('messaging:health', ['--json' => true]);
            $times[] = (hrtime(true) - $started) / 1_000_000_000;
            self::assertSame(1, $exit, 'a warning for the backlog, the dead letters and the circuit: '.$kernel->output());
        }

        $file = getenv('LRM_TEST_HEALTH_TIMES');

        if (is_string($file) && $file !== '') {
            file_put_contents($file, sprintf("%s rows=%d times=%s\n", $server, $rows, implode(',', array_map(static fn (float $t): string => number_format($t, 3), $times))), FILE_APPEND);
        }

        self::assertLessThan(1.0, min($times), 'the best of three runs took '.round(min($times), 3).' s on '.$rows.' rows');
        self::assertLessThan(2.0, max($times), 'the slowest run took '.round(max($times), 3).' s');
    }

    /** Delivered deliveries and completed messages, made by the server in two statements. */
    private function seedFinished(Connection $db, int $count, string $endpoint): void
    {
        $columns = 'id, tenant_id, producer, event_type, aggregate_type, aggregate_id, payload, payload_hash, payload_bytes, correlation_id, occurred_at, status';

        if ($db->getDriverName() === 'pgsql') {
            $db->statement("INSERT INTO outbox_messages ({$columns}) SELECT gen_random_uuid(), 'default', 'app', 'order.placed', 'order', '1', '{}', repeat('a', 64), 2, 'c', now(), 'completed' FROM generate_series(1, {$count})");
        } else {
            $db->statement("SET SESSION cte_max_recursion_depth = {$count} + 10");
            $db->statement("INSERT INTO outbox_messages ({$columns}) WITH RECURSIVE seq (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM seq WHERE n < {$count}) SELECT UUID(), 'default', 'app', 'order.placed', 'order', '1', '{}', REPEAT('a', 64), 2, 'c', UTC_TIMESTAMP(6), 'completed' FROM seq");
        }

        $now = $db->getDriverName() === 'pgsql' ? 'now()' : 'UTC_TIMESTAMP(6)';
        $uuid = $db->getDriverName() === 'pgsql' ? 'gen_random_uuid()' : 'UUID()';
        $db->statement("INSERT INTO outbox_deliveries (id, tenant_id, message_id, endpoint_id, max_attempts, available_at, endpoint_config_version, status) SELECT {$uuid}, 'default', id, ?, 12, {$now}, 1, 'delivered' FROM outbox_messages", [$endpoint]);
    }
}
