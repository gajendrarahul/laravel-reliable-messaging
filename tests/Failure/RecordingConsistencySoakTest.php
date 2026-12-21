<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageRecorded;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingEventPublisher;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * S1 (docs/product/success-criteria.md): across 10,000 recordings with random host rollbacks (30%),
 * no message is lost and none is a phantom. Every order that committed has its message, every message
 * has its order, and a rolled-back transaction leaves nothing: no message, no delivery, no event.
 *
 * LRM_TEST_SOAK_ITERATIONS changes the length (default 10,000) and LRM_TEST_SEED repeats a run.
 */
#[Group('slow')]
final class RecordingConsistencySoakTest extends RecordingTestCase
{
    #[DataProvider('engines')]
    public function test_committed_orders_and_their_messages_are_the_same_set_after_random_rollbacks(string $server): void
    {
        $iterations = (int) (getenv('LRM_TEST_SOAK_ITERATIONS') ?: 10_000);
        $seed = (int) (getenv('LRM_TEST_SEED') ?: random_int(1, PHP_INT_MAX));
        mt_srand($seed);
        $message = "seed {$seed}";

        $db = $this->recordingDatabase($server);
        $events = new RecordingEventPublisher;
        $this->application()->instance(EventPublisher::class, $events);
        $endpoints = 3;

        for ($i = 0; $i < $endpoints; $i++) {
            $this->insertEndpoint($db);
        }

        $committed = [];
        $rolledBack = 0;
        $retried = 0;

        for ($order = 1; $order <= $iterations; $order++) {
            $roll = mt_rand(1, 100);

            try {
                $db->transaction(function () use ($db, $order, $roll): void {
                    $db->table('orders')->insert(['id' => $order]);
                    $this->recorder()->record(new SampleEvent(aggregateId: (string) $order, idempotencyKey: "order-{$order}"));

                    // 30% of the host's transactions fail after the message was recorded.
                    if ($roll <= 30) {
                        throw new \DomainException('payment declined');
                    }
                });
                $committed[] = $order;
            } catch (\DomainException) {
                $rolledBack++;

                // The host retries the same fact, as a job would, and that attempt may commit.
                if (mt_rand(1, 100) <= 40) {
                    $retried++;
                    $db->transaction(function () use ($db, $order): void {
                        $db->table('orders')->insert(['id' => $order]);
                        $this->recorder()->record(new SampleEvent(aggregateId: (string) $order, idempotencyKey: "order-{$order}"));
                    });
                    $committed[] = $order;
                }
            }
        }

        self::assertGreaterThan(0, $rolledBack, $message);
        self::assertGreaterThan(0, $retried, $message);

        $orders = array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : -1, $db->table('orders')->orderBy('id')->pluck('id')->all());
        $recorded = array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : -1, $db->table('outbox_messages')->orderBy('aggregate_id')->pluck('aggregate_id')->all());
        sort($recorded);

        self::assertSame($committed, $orders, "{$message}: the orders that committed");
        self::assertSame($orders, $recorded, "{$message}: a message for every order and an order for every message");
        self::assertSame(count($committed) * $endpoints, $db->table('outbox_deliveries')->count(), "{$message}: deliveries of committed messages only");
        self::assertSame(0, $db->table('outbox_deliveries')->whereNotIn('message_id', $db->table('outbox_messages')->select('id'))->count(), $message);
        self::assertSame(
            count($committed),
            count(array_filter($events->published, static fn (object $event): bool => $event instanceof MessageRecorded && ! $event->duplicate)),
            "{$message}: an event for every committed message and none for a rollback",
        );
    }
}
