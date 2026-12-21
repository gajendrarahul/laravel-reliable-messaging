<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\DeadlockCounter;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * The control of DeadlockSoakTest: a soak that reports "no deadlock" means something only if the
 * counter does move when there is one. Two processes lock two rows in opposite orders.
 */
#[RequiresPhpExtension('posix')]
final class DeadlockCounterTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_a_real_deadlock_moves_the_counter(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $one = $this->insertEndpoint($db);
        $two = $this->insertEndpoint($db);
        $before = DeadlockCounter::read($db, $server);

        $db->beginTransaction();
        $db->table('webhook_endpoints')->where('id', $one)->lockForUpdate()->first();
        $partner = WorkerProcesses::start(1, 'deadlock-partner', $server, json_encode(['first' => $two, 'second' => $one], JSON_THROW_ON_ERROR));
        $partner->waitForFile('locked');
        $partner->createFile('go-on');
        // The partner is now waiting for the row held here.
        usleep(500_000);

        try {
            $db->table('webhook_endpoints')->where('id', $two)->lockForUpdate()->first();
            $victim = 'partner';
        } catch (QueryException) {
            $victim = 'test';
        }

        $db->rollBack();
        $result = $partner->results()[0];

        self::assertSame(1, DeadlockCounter::read($db, $server) - $before, "the victim was the {$victim}: ".json_encode($result));
        self::assertSame($victim === 'test' ? 'locked' : 'deadlock', $result['result'] ?? null);
    }
}
