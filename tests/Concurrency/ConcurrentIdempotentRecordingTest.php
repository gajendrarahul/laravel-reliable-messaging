<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

final class ConcurrentIdempotentRecordingTest extends RecordingTestCase
{
    private const WORKERS = 20;

    #[DataProvider('engines')]
    public function test_twenty_processes_recording_one_fact_store_one_message(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $this->insertEndpoint($db);

        $results = WorkerProcesses::run(self::WORKERS, 'record-loop', $server);

        self::assertSame([], array_values(array_filter(array_column($results, 'error'))));
        $id = $this->storedMessage($db)['id'];
        self::assertSame(array_fill(0, self::WORKERS, $id), array_column($results, 'id'));
        $duplicates = array_filter(array_column($results, 'duplicate'));
        self::assertCount(self::WORKERS - 1, $duplicates, 'Exactly one worker created the message.');
        self::assertSame(1, $db->table('outbox_deliveries')->count());
    }
}
