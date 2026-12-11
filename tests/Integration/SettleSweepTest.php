<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryCounts;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The safety net for a message that some code path forgot to settle. */
final class SettleSweepTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_it_settles_old_messages_that_have_nothing_left_to_send(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $old = ['recorded_at' => '2026-01-01 00:00:00'];
        $delivered = $this->insertMessage($db, $old);
        $this->insertDelivery($db, $delivered, $endpoint, ['status' => 'delivered']);
        $dead = $this->insertMessage($db, $old);
        $this->insertDelivery($db, $dead, $endpoint, ['status' => 'dead_lettered']);
        $open = $this->insertMessage($db, $old);
        $this->insertDelivery($db, $open, $endpoint);
        // Recent enough that its own completion may still be in progress.
        $recent = $this->insertMessage($db);
        $this->insertDelivery($db, $recent, $endpoint, ['status' => 'delivered']);

        self::assertSame(2, $this->recover()->total(RecoveryCounts::SETTLED));

        self::assertSame(
            ['completed', 'dead_lettered', 'pending', 'pending'],
            array_map(fn (string $id): mixed => $this->row($db, 'outbox_messages', $id)['status'], [$delivered, $dead, $open, $recent]),
        );
        self::assertContains('warning messaging.settle.repaired', $this->logger->lines);
    }

    #[DataProvider('engines')]
    public function test_on_a_healthy_system_it_does_nothing_and_says_nothing(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->pending($db, 3);

        self::assertTrue($this->recover()->isEmpty());
        self::assertNotContains('warning messaging.settle.repaired', $this->logger->lines);
    }
}
