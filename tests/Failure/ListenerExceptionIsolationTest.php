<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitOpened;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryAttemptFailed;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliverySucceeded;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

/** A host's listener is not part of delivery: whatever it throws, the committed state stands. */
final class ListenerExceptionIsolationTest extends CircuitTestCase
{
    #[DataProvider('engines')]
    public function test_listeners_that_throw_on_every_event_change_nothing_in_the_database(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->application()->forgetInstance(EventPublisher::class);
        $calls = new \ArrayObject;

        foreach ([DeliverySucceeded::class, DeliveryAttemptFailed::class, DeliveryDeadLettered::class, CircuitOpened::class] as $event) {
            Event::listen($event, static function () use ($calls, $event): never {
                $calls->append($event);

                throw new \RuntimeException('the host listener is broken');
            });
        }

        $good = $this->insertEndpoint($db);
        $bad = $this->insertEndpoint($db);
        $this->pending($db, 4, [], $good);
        $this->pending($db, 6, [], $bad);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(200));

        $this->work();
        self::assertSame(4 + 6, $db->table('outbox_deliveries')->where('status', 'delivered')->count());
        self::assertCount(10, $calls);
        self::assertSame(10, $db->table('outbox_attempts')->count());
        self::assertSame(10, $db->table('outbox_messages')->where('status', 'completed')->count());
        self::assertSame(10, count(array_keys($this->logger->lines, 'error messaging.listener_failed', true)));
    }

    #[DataProvider('engines')]
    public function test_a_failure_path_with_throwing_listeners_still_retries_dead_letters_and_opens_the_circuit(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $this->application()->forgetInstance(EventPublisher::class);

        foreach ([DeliveryAttemptFailed::class, DeliveryDeadLettered::class, CircuitOpened::class] as $event) {
            Event::listen($event, static function (): never {
                throw new \RuntimeException('the host listener is broken');
            });
        }

        $endpoint = $this->insertEndpoint($db);
        $this->pending($db, 5, ['max_attempts' => 1], $endpoint);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(503));

        $this->work();

        self::assertSame(5, $db->table('outbox_deliveries')->where('status', 'dead_lettered')->count());
        self::assertSame('open', $this->breaker($db, $endpoint)['state']);
    }
}
