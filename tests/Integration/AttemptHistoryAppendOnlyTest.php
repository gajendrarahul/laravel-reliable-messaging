<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Tests\Support\AppendOnlyTables;
use Gajendrarahul\ReliableMessaging\Tests\Support\RetentionTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * S3: no attempt row is ever updated or deleted except by pruning. The table carries a trigger that
 * refuses both, and every way an outbound delivery can end is taken: success, retry, dead letter,
 * replay, an abandoned attempt that recovery records, and a lease that expired before any attempt.
 * After each step the rows that were there before are still there, unchanged.
 */
final class AttemptHistoryAppendOnlyTest extends RetentionTestCase
{
    private const TABLES = ['outbox_attempts'];

    /**
     * @return array<string, array<string, mixed>> every attempt row, by id
     */
    private function history(Connection $db): array
    {
        $rows = [];

        foreach ($db->table('outbox_attempts')->orderBy('id')->get() as $row) {
            $columns = [];

            foreach ((array) $row as $column => $value) {
                $columns[(string) $column] = $value;
            }

            $rows[$this->text($columns['id'])] = $columns;
        }

        return $rows;
    }

    /**
     * @param  array<string, array<string, mixed>>  $before
     * @return array<string, array<string, mixed>> the history now
     */
    private function onlyAdded(Connection $db, array $before, string $step): array
    {
        $after = $this->history($db);

        foreach ($before as $id => $row) {
            self::assertArrayHasKey($id, $after, "{$step}: an attempt row was removed");
            self::assertEquals($row, $after[$id], "{$step}: an attempt row was changed");
        }

        return $after;
    }

    #[DataProvider('engines')]
    public function test_the_trigger_refuses_an_update_and_a_delete(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        AppendOnlyTables::install($db, $server, self::TABLES);
        $this->pending($db, 1);
        $this->transport->willReturn(TransportResult::response(200));
        $this->deliver($this->claimOne());
        self::assertCount(1, $this->history($db));

        foreach ([
            static fn () => $db->table('outbox_attempts')->update(['worker_id' => 'changed']),
            static fn () => $db->table('outbox_attempts')->delete(),
        ] as $change) {
            try {
                $change();
                self::fail('The trigger did not refuse a change of the history.');
            } catch (QueryException $e) {
                self::assertStringContainsString('lrm_test', $e->getMessage());
            }
        }

        self::assertCount(1, $this->history($db));
    }

    #[DataProvider('engines')]
    public function test_every_way_a_delivery_ends_only_adds_attempt_rows(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        AppendOnlyTables::install($db, $server, self::TABLES);
        $history = [];

        // Delivered at once.
        $this->pending($db, 1);
        $this->transport->willReturn(TransportResult::response(200));
        $this->deliver($this->claimOne());
        $history = $this->onlyAdded($db, $history, 'delivered');
        self::assertCount(1, $history);

        // Two failures and a dead letter, then a replay and a delivery.
        [$id] = $this->pending($db, 1, ['max_attempts' => 2]);

        foreach ([1, 2] as $ignored) {
            $this->makeDue($db, $id);
            $this->transport->willReturn(TransportResult::response(503));
            $this->deliver($this->claimOne());
            $history = $this->onlyAdded($db, $history, 'retry and dead letter');
        }

        self::assertSame('dead_lettered', $this->delivery($db, $id)['status']);
        $this->manager()->replayOutbound($this->tenant(), $this->ids([$id]), 'user:7', 'receiver is back', 3);
        $history = $this->onlyAdded($db, $history, 'replay');
        $this->transport->willReturn(TransportResult::response(200));
        $this->deliver($this->claimOne());
        $history = $this->onlyAdded($db, $history, 'delivered after replay');
        self::assertSame('delivered', $this->delivery($db, $id)['status']);

        // A worker that began an attempt and died: recovery writes the abandoned row, and a retry follows.
        [$abandoned] = $this->pending($db, 1);
        $leased = $this->claimOne();
        $this->deliveries()->beginAttempt($this->tenant(), $leased->id, $leased->lease, 60);
        $this->expireLease($db, $abandoned);
        $this->recover();
        $history = $this->onlyAdded($db, $history, 'abandoned');
        self::assertSame(['abandoned'], array_column($this->attempts($db, $abandoned), 'outcome'));
        $this->makeDue($db, $abandoned);
        $this->transport->willReturn(TransportResult::response(200));
        $this->deliver($this->claimOne());
        $history = $this->onlyAdded($db, $history, 'delivered after abandoned');

        // A lease that expired before any attempt began: given back, nothing written.
        [$unstarted] = $this->pending($db, 1);
        $this->claimOne();
        $this->expireLease($db, $unstarted);
        $before = count($history);
        $this->recover();
        $history = $this->onlyAdded($db, $history, 'released');
        self::assertCount($before, $history);
        $this->transport->willReturn(TransportResult::response(200));
        $this->deliver($this->claimOne());
        $history = $this->onlyAdded($db, $history, 'delivered after release');

        self::assertEquals([1, 2, 3], array_column($this->attempts($db, $id), 'attempt_number'));
        self::assertEquals([1, 2], array_column($this->attempts($db, $abandoned), 'attempt_number'));
    }

    #[DataProvider('engines')]
    public function test_pruning_is_the_one_path_that_deletes_and_it_does_so_once_the_triggers_are_gone(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->finished($db);
        AppendOnlyTables::install($db, $server, self::TABLES);

        [$exit] = $this->artisanCommand('outbox:prune', ['--delivered-days' => 1]);

        // With the trigger in place the prune is refused and removes nothing: it is the only code that deletes.
        self::assertNotSame(0, $exit);
        self::assertSame(1, $db->table('outbox_attempts')->count());

        AppendOnlyTables::remove($db, $server, self::TABLES);
        [$exit] = $this->artisanCommand('outbox:prune', ['--delivered-days' => 1]);

        self::assertSame(0, $exit);
        self::assertSame(0, $db->table('outbox_attempts')->count());
    }
}
