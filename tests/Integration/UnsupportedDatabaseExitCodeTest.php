<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;

/** A database that cannot be claimed from safely gets no workers, and no fallback. */
final class UnsupportedDatabaseExitCodeTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_both_commands_exit_with_3(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $db->statement($db->getDriverName() === 'pgsql'
            ? 'DROP INDEX ix_deliveries_claim'
            : 'DROP INDEX ix_deliveries_claim ON outbox_deliveries');
        $kernel = $this->application()->make(Kernel::class);

        $exit = $kernel->call('outbox:work', ['--stop-when-empty' => true]);
        // Reading the output empties it.
        $output = $kernel->output();

        self::assertSame(3, $exit, $output);
        self::assertStringContainsString('ix_deliveries_claim', $output);
        self::assertContains('critical messaging.worker.capability_refused', $this->logger->lines);
        self::assertSame('pending', $this->delivery($db, $id)['status']);
        self::assertSame(3, $kernel->call('outbox:recover-expired'), $kernel->output());
    }
}
