<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class GracefulShutdownTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_sigterm_mid_batch_finishes_one_delivery_releases_nine_and_exits_cleanly(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $ids = $this->pending($db, 10);
        $worker = WorkerProcesses::start(1, 'command', $server, '{"batch":10,"sendMs":1000}');
        $worker->waitForFile('sending');

        $worker->signal(SIGTERM);
        $result = $worker->results()[0];

        self::assertSame(0, $result['exit'] ?? null, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertIsString($result['output']);
        self::assertStringContainsString('Stopped (signal) after 1 deliveries', $result['output']);
        self::assertSame('delivered', $this->delivery($db, $ids[0])['status']);
        self::assertSame(9, $db->table('outbox_deliveries')
            ->where('status', 'pending')->where('attempt_count', 0)->whereNull('lease_token')->count());
    }
}
