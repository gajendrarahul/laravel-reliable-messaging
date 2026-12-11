<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class SettleTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_a_message_completes_when_its_last_delivery_succeeds(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$message, $first, $second] = $this->fanOut($db);

        $this->deliver($this->claimOne());
        self::assertSame('pending', $this->row($db, 'outbox_messages', $message)['status']);

        $this->deliver($this->claimOne());
        $stored = $this->row($db, 'outbox_messages', $message);
        self::assertSame('completed', $stored['status']);
        self::assertNotNull($stored['completed_at']);
        self::assertSame(['delivered', 'delivered'], [$this->delivery($db, $first)['status'], $this->delivery($db, $second)['status']]);
    }

    /**
     * @param  array<string, mixed>  $first  columns of the first delivery
     * @return array{string, string, string} a message and its two deliveries
     */
    private function fanOut(Connection $db, array $first = []): array
    {
        $message = $this->insertMessage($db);

        return [
            $message,
            $this->insertDelivery($db, $message, $this->insertEndpoint($db), $first),
            $this->insertDelivery($db, $message, $this->insertEndpoint($db), ['available_at' => '2026-01-02 00:00:00']),
        ];
    }
}
