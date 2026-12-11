<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** A worker process dies at the worst moments (docs/testing/failure-injection.md). */
#[RequiresPhpExtension('posix')]
final class WorkerCrashTest extends DispatchTestCase
{
    /** FI-1: the request has gone out and nothing records it. It is sent again. */
    #[DataProvider('engines')]
    public function test_fi1_dying_while_sending_means_the_delivery_is_sent_again(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);

        WorkerProcesses::run(1, 'work', $server, '{"die":"send"}');

        $this->assertLeftInFlight($db, $id);
        $this->assertRecoveredAndDelivered($db, $id);
    }

    /** FI-3: dying inside the transaction that stores the result leaves none of it behind. */
    #[DataProvider('engines')]
    public function test_fi3_dying_while_recording_the_result_rolls_all_of_it_back(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);

        WorkerProcesses::run(1, 'work', $server, '{"die":"record"}');

        // The database notices the dead connection and rolls back.
        $this->assertLeftInFlight($db, $id);
        self::assertSame('pending', $this->messageStatusOf($db, $id));
        $this->assertRecoveredAndDelivered($db, $id);
    }

    private function assertLeftInFlight(Connection $db, string $id): void
    {
        $row = $this->delivery($db, $id);
        self::assertSame('in_flight', $row['status']);
        self::assertEquals(1, $row['attempt_count']);
        self::assertSame([], $this->attempts($db, $id));
    }

    private function assertRecoveredAndDelivered(Connection $db, string $id): void
    {
        $this->expireLease($db, $id);
        $this->recover();
        $this->makeDue($db, $id);
        $this->work();

        self::assertSame('delivered', $this->delivery($db, $id)['status']);
        self::assertSame(['abandoned', 'delivered'], array_column($this->attempts($db, $id), 'outcome'));
        self::assertSame('completed', $this->messageStatusOf($db, $id));
    }
}
