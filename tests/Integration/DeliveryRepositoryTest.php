<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CancelledDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\PlannedDelivery;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Tests\Support\IntegrationTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class DeliveryRepositoryTest extends IntegrationTestCase
{
    #[DataProvider('engines')]
    public function test_planned_deliveries_are_stored_pending_and_due(string $server): void
    {
        $db = $this->freshDatabase($server);
        $message = $this->insertMessage($db);
        $endpoint = $this->insertEndpoint($db);
        $delivery = new PlannedDelivery(new DeliveryId(Uuid::uuid7()->toString()), new EndpointId($endpoint), 7, 3);

        $this->deliveries()->insertPlanned($this->tenant(), new MessageId($message), [$delivery]);

        $row = (array) $db->table('outbox_deliveries')->first();
        self::assertSame($delivery->id->value, $row['id']);
        self::assertSame($message, $row['message_id']);
        self::assertSame($endpoint, $row['endpoint_id']);
        self::assertSame('pending', $row['status']);
        self::assertEquals(7, $row['max_attempts']);
        self::assertEquals(3, $row['endpoint_config_version']);
        self::assertEquals(0, $row['attempt_count']);
        self::assertNotNull($row['available_at']);
    }

    #[DataProvider('engines')]
    public function test_cancelling_touches_only_pending_deliveries_of_that_endpoint_and_tenant(string $server): void
    {
        $db = $this->freshDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $other = $this->insertEndpoint($db);
        $pending = $this->insertDelivery($db, $this->insertMessage($db), $endpoint);
        $delivered = $this->insertDelivery($db, $this->insertMessage($db), $endpoint, ['status' => 'delivered']);
        $elsewhere = $this->insertDelivery($db, $this->insertMessage($db), $other);

        $nothing = $db->transaction(fn () => $this->deliveries()->cancelPendingForEndpoint($this->tenant('other'), new EndpointId($endpoint)));
        $cancelled = $db->transaction(fn () => $this->deliveries()->cancelPendingForEndpoint($this->tenant(), new EndpointId($endpoint)));

        self::assertSame([], $nothing);
        self::assertSame([$pending], array_map(static fn (CancelledDelivery $d): string => $d->id->value, $cancelled));
        self::assertSame('cancelled', $this->statusOf($db, $pending));
        self::assertSame('delivered', $this->statusOf($db, $delivered));
        self::assertSame('pending', $this->statusOf($db, $elsewhere));
        self::assertNotNull($db->table('outbox_deliveries')->where('id', $pending)->value('cancelled_at'));
    }

    #[DataProvider('engines')]
    public function test_settling_sets_the_message_status_from_its_deliveries(string $server): void
    {
        $db = $this->freshDatabase($server);
        $message = $this->insertMessage($db);
        $first = $this->insertDelivery($db, $message, $this->insertEndpoint($db), ['status' => 'delivered']);
        $second = $this->insertDelivery($db, $message, $this->insertEndpoint($db));

        self::assertSame(MessageStatus::Pending, $this->settle($db, $message));

        $db->table('outbox_deliveries')->where('id', $second)->update(['status' => 'dead_lettered']);
        self::assertSame(MessageStatus::DeadLettered, $this->settle($db, $message));
        self::assertNull($db->table('outbox_messages')->value('completed_at'));

        $db->table('outbox_deliveries')->where('id', $second)->update(['status' => 'cancelled']);
        self::assertSame(MessageStatus::Completed, $this->settle($db, $message));
        self::assertSame('completed', $db->table('outbox_messages')->value('status'));
        self::assertNotNull($db->table('outbox_messages')->value('completed_at'));
        self::assertSame('delivered', $this->statusOf($db, $first));
    }

    private function settle(Connection $db, string $message): MessageStatus
    {
        return $db->transaction(fn (): MessageStatus => $this->application()->make(MessageRepository::class)
            ->settle($this->tenant(), new MessageId($message))->status);
    }

    private function statusOf(Connection $db, string $delivery): mixed
    {
        return $db->table('outbox_deliveries')->where('id', $delivery)->value('status');
    }

    private function deliveries(): DeliveryRepository
    {
        return $this->application()->make(DeliveryRepository::class);
    }

    private function tenant(string $id = 'default'): TenantContext
    {
        return new TenantContext($id, 'lrm');
    }
}
