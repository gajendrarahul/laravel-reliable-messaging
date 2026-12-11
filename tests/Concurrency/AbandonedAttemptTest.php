<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** Invariant C4: an attempt that never reports back is still recorded, once. */
#[RequiresPhpExtension('posix')]
final class AbandonedAttemptTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_a_worker_killed_while_sending_leaves_a_delivery_that_is_recovered(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $worker = WorkerProcesses::start(1, 'work', $server, '{"hold":true}');
        $worker->waitForFile('sending');

        $worker->signal(SIGKILL);
        $worker->results();

        $row = $this->delivery($db, $id);
        self::assertSame('in_flight', $row['status']);
        self::assertEquals(1, $row['attempt_count']);
        self::assertTrue($this->recover()->isEmpty(), 'The lease has not expired yet.');

        $this->expireLease($db, $id);
        $this->recover();
        $this->makeDue($db, $id);
        $this->work();

        self::assertSame('delivered', $this->delivery($db, $id)['status']);
        self::assertSame(['abandoned', 'delivered'], array_column($this->attempts($db, $id), 'outcome'));
    }
}
