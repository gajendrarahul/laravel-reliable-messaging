<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\InboxTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

/** The same webhook arriving fifty times at once is stored once (invariant I1). */
final class InboxDedupConcurrencyTest extends InboxTestCase
{
    #[DataProvider('engines')]
    public function test_fifty_simultaneous_deliveries_of_one_webhook_make_one_message(string $server): void
    {
        $db = $this->processingDatabase($server);

        $results = WorkerProcesses::run(50, 'inbox-ingest', $server, '{"id":"evt_same","body":"{\"order\":5}"}');

        $statuses = [];
        $ids = [];

        foreach ($results as $result) {
            self::assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
            self::assertSame(202, $result['status']);
            $statuses[] = $result['answer'];
            $ids[] = is_string($result['id'] ?? null) ? $result['id'] : '';
        }

        self::assertCount(1, array_unique($ids), 'the answers named different messages');
        self::assertSame(1, count(array_filter($statuses, static fn (mixed $answer): bool => $answer === 'accepted')), 'exactly one is accepted as new');
        self::assertSame(49, count(array_filter($statuses, static fn (mixed $answer): bool => $answer === 'duplicate')));
        self::assertSame(1, $db->table('inbox_messages')->count());
        self::assertEquals(49, $db->table('inbox_messages')->value('duplicate_count'));
    }
}
