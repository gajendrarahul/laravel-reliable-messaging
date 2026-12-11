<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class RecordPlansDeliveriesTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_each_subscribed_endpoint_gets_one_delivery(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $all = $this->createEndpoint('all', ['*'])->id->value;
        $limited = $this->endpoints()->create(
            $this->tenant(),
            new EndpointDefinition('limited', 'https://example.test', ['order.*', 'order.placed'], maxAttempts: 3),
            'user:1',
        )->id->value;
        $this->createEndpoint('invoices', ['invoice.*']);

        $recorded = $this->recordInTransaction($db, new SampleEvent);

        self::assertSame(2, $recorded->deliveryCount);
        self::assertSame(MessageStatus::Pending, $recorded->status);
        self::assertEquals(2, $this->storedMessage($db)['delivery_count']);
        self::assertSame('pending', $this->storedMessage($db)['status']);
        self::assertEquals(
            [$all => [12, 'pending'], $limited => [3, 'pending']],
            $this->deliveries($db),
        );
    }

    #[DataProvider('engines')]
    public function test_a_duplicate_adds_no_deliveries_even_if_endpoints_were_added_since(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $this->createEndpoint('first');
        $original = $this->recordInTransaction($db, new SampleEvent(idempotencyKey: 'k'));
        $this->createEndpoint('second');

        $again = $this->recordInTransaction($db, new SampleEvent(idempotencyKey: 'k'));

        self::assertTrue($again->duplicate);
        self::assertSame(1, $again->deliveryCount);
        self::assertSame($original->messageId, $again->messageId);
        self::assertSame(1, $db->table('outbox_deliveries')->count());
    }

    #[DataProvider('engines')]
    public function test_a_host_rollback_removes_the_deliveries_too(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $this->createEndpoint();

        $db->beginTransaction();
        $this->recorder()->record(new SampleEvent);
        self::assertSame(1, $db->table('outbox_deliveries')->count());
        $db->rollBack();

        self::assertSame(0, $db->table('outbox_deliveries')->count());
        self::assertSame(0, $db->table('outbox_messages')->count());
    }

    /**
     * @return array<string, array{int, mixed}> endpoint id => max attempts and status
     */
    private function deliveries(Connection $db): array
    {
        $deliveries = [];

        foreach ($db->table('outbox_deliveries')->get() as $row) {
            $row = (array) $row;
            self::assertIsString($row['endpoint_id']);
            self::assertIsNumeric($row['max_attempts']);
            $deliveries[$row['endpoint_id']] = [(int) $row['max_attempts'], $row['status']];
        }

        return $deliveries;
    }
}
