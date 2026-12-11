<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryCancelled;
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

    #[DataProvider('engines')]
    public function test_one_dead_delivery_dead_letters_the_message_once_the_rest_are_done(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$message, $first] = $this->fanOut($db, ['max_attempts' => 1]);
        $this->transport->willReturn(TransportResult::response(500), TransportResult::response(200));

        $this->work();

        self::assertSame('dead_lettered', $this->delivery($db, $first)['status']);
        self::assertSame('dead_lettered', $this->row($db, 'outbox_messages', $message)['status']);
    }

    /** Closes the gap pinned by ArchiveDuringRecordingTest: nothing is sent to an archived endpoint. */
    #[DataProvider('engines')]
    public function test_a_delivery_for_an_archived_endpoint_is_cancelled_instead_of_sent(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $endpoint = $this->insertEndpoint($db, ['archived_at' => '2026-01-01 00:00:00']);
        [$id] = $this->pending($db, endpoint: $endpoint);

        $this->work();

        $row = $this->delivery($db, $id);
        self::assertSame('cancelled', $row['status']);
        self::assertNotNull($row['cancelled_at']);
        self::assertSame('endpoint_archived', $row['last_failure_code']);
        self::assertEquals(0, $row['attempt_count']);
        self::assertSame([], $this->attempts($db, $id));
        self::assertSame('completed', $this->messageStatusOf($db, $id));
        self::assertSame([], $this->transport->requests());
        self::assertCount(1, $this->published(DeliveryCancelled::class));
    }

    #[DataProvider('engines')]
    public function test_a_delivery_for_a_disabled_endpoint_waits_without_using_an_attempt(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $endpoint = $this->insertEndpoint($db, ['enabled' => false]);
        [$id] = $this->pending($db, endpoint: $endpoint);

        $this->work();

        $row = $this->delivery($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertSame(300.0, round($this->seconds($row['available_at']) - $this->seconds($row['updated_at'])));
        self::assertEquals(0, $row['attempt_count']);
        self::assertEquals(1, $row['deferral_count']);
        self::assertSame([], $this->transport->requests());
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
