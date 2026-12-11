<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\StopSignal;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\WorkerOptions;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class WorkerSignalTest extends DispatchTestCase
{
    /** The delivery being sent is finished; the ones still waiting are given back. */
    #[DataProvider('engines')]
    public function test_a_signal_finishes_the_current_delivery_and_releases_the_rest(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $ids = $this->pending($db, 5);
        $this->transport->using(static function (): null {
            posix_kill((int) getmypid(), SIGTERM);

            return null;
        });
        $stop = new StopSignal;
        self::assertTrue($stop->listen());

        try {
            $summary = $this->work(new WorkerOptions(batch: 5, memoryMb: 4096), $stop);
        } finally {
            $stop->restore();
        }

        self::assertSame(['signal', 1], [$summary->reason, $summary->processed]);
        self::assertSame('delivered', $this->delivery($db, $ids[0])['status']);

        foreach (array_slice($ids, 1) as $id) {
            $row = $this->delivery($db, $id);
            self::assertSame(['pending', null], [$row['status'], $row['lease_token']]);
            self::assertEquals(0, $row['attempt_count']);
        }
    }

    public function test_the_previous_handlers_come_back_afterwards(): void
    {
        $before = pcntl_signal_get_handler(SIGINT);
        $stop = new StopSignal;

        $stop->listen();
        posix_kill((int) getmypid(), SIGINT);
        pcntl_signal_dispatch();
        $stop->restore();

        self::assertTrue($stop->requested());
        self::assertSame($before, pcntl_signal_get_handler(SIGINT));
    }
}
