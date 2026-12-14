<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitClosed;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitHalfOpened;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitOpened;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryAttemptFailed;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeferred;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryLeaseExpired;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryRetryScheduled;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliverySucceeded;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageCompleted;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Outbox\StaleLeaseResultDiscarded;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The event audit: for each event the code publishes, it is published once per
 * occurrence, and by then the transaction that caused it has committed.
 */
final class EventsAfterCommitTest extends CircuitTestCase
{
    /** @var array<class-string, list<int>> class => the transaction level at each publish */
    private array $levels = [];

    private function watch(Connection $db): void
    {
        $this->events->onPublish = function (object $event) use ($db): void {
            $this->levels[$event::class][] = $db->transactionLevel();
        };
    }

    /**
     * @param  class-string  $class
     */
    private function assertAfterCommit(string $class, int $times): void
    {
        self::assertSame(array_fill(0, $times, 0), $this->levels[$class] ?? [], "{$class}: {$times} time(s), outside any transaction");
    }

    #[DataProvider('engines')]
    public function test_success_failure_retry_and_dead_letter_events_fire_once_each_after_commit(string $server): void
    {
        config()->set('reliable-messaging.circuit_breaker.enabled', false);
        $db = $this->circuitDatabase($server);
        $this->watch($db);
        $endpoint = $this->insertEndpoint($db);
        $this->pending($db, 1, [], $endpoint);
        $this->pending($db, 1, ['max_attempts' => 2, 'available_at' => '2026-01-01 01:00:00'], $endpoint);
        $this->pending($db, 1, ['max_attempts' => 1, 'available_at' => '2026-01-01 02:00:00'], $endpoint);
        $this->transport->willReturn(TransportResult::response(200), TransportResult::response(503), TransportResult::response(503));

        $this->work();

        $this->assertAfterCommit(DeliverySucceeded::class, 1);
        $this->assertAfterCommit(MessageCompleted::class, 1);
        $this->assertAfterCommit(DeliveryAttemptFailed::class, 2);
        $this->assertAfterCommit(DeliveryRetryScheduled::class, 1);
        $this->assertAfterCommit(DeliveryDeadLettered::class, 1);
        $this->assertAfterCommit(MessageDeadLettered::class, 1);
    }

    #[DataProvider('engines')]
    public function test_circuit_and_deferral_events_fire_once_each_after_commit(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->watch($db);
        $endpoint = $this->insertEndpoint($db);
        $this->failTimes($db, $endpoint, 5);
        $this->assertAfterCommit(CircuitOpened::class, 1);

        $this->pending($db, 1, [], $endpoint);
        $this->work();
        $this->assertAfterCommit(DeliveryDeferred::class, 1);

        $this->setBreaker($db, $endpoint, ['next_probe_at' => gmdate('Y-m-d H:i:s', time() - 5)]);
        $this->sendOne($db, $endpoint, TransportResult::response(200));
        $this->assertAfterCommit(CircuitHalfOpened::class, 1);
        $this->assertAfterCommit(CircuitClosed::class, 1);
    }

    #[DataProvider('engines')]
    public function test_the_event_for_a_recovered_lease_fires_after_commit(string $server): void
    {
        config()->set('reliable-messaging.circuit_breaker.enabled', false);
        $db = $this->circuitDatabase($server);
        $this->watch($db);
        [$id] = $this->pending($db, 1);
        $this->claimOne();
        $this->expireLease($db, $id);

        $this->recover();

        $this->assertAfterCommit(DeliveryLeaseExpired::class, 1);
        self::assertArrayNotHasKey(DeliveryRetryScheduled::class, $this->levels, 'no attempt had started, so none was used');
    }

    #[DataProvider('engines')]
    public function test_a_result_that_lost_its_lease_publishes_the_stale_event_and_no_success(string $server): void
    {
        config()->set('reliable-messaging.circuit_breaker.enabled', false);
        $db = $this->circuitDatabase($server);
        $this->watch($db);
        [$id] = $this->pending($db, 1);
        // The lease changes hands while the request is on the wire.
        $this->transport->using(static function () use ($db, $id): TransportResult {
            $db->table('outbox_deliveries')->where('id', $id)->update(['lease_token' => '00000000-0000-4000-8000-000000000000']);

            return TransportResult::response(200);
        });

        $this->deliver($this->claimOne());

        self::assertSame([], $this->levels[DeliverySucceeded::class] ?? [], 'a discarded result is not a success');
        $this->assertAfterCommit(StaleLeaseResultDiscarded::class, 1);
    }
}
