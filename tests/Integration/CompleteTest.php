<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryResult;
use Gajendrarahul\ReliableMessaging\Contracts\RandomSource;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\CompletionCommand;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportRequest;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResultKind;
use Gajendrarahul\ReliableMessaging\Events\Outbox\StaleLeaseResultDiscarded;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\FixedRandomSource;
use PHPUnit\Framework\Attributes\DataProvider;

final class CompleteTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_a_success_marks_the_delivery_and_records_the_attempt(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $this->transport->willReturn(TransportResult::response(202, 41));

        $report = $this->deliver($this->claimOne(), 'host:1:abcd');

        self::assertSame(DeliveryResult::Delivered, $report->result);
        $row = $this->delivery($db, $id);
        self::assertSame('delivered', $row['status']);
        self::assertNotNull($row['delivered_at']);
        self::assertSame([null, null, null], [$row['lease_token'], $row['lease_expires_at'], $row['leased_by']]);
        self::assertEquals(202, $row['last_http_status']);
        self::assertNull($row['last_failure_class']);

        $attempts = $this->attempts($db, $id);
        self::assertCount(1, $attempts);
        self::assertEquals(1, $attempts[0]['attempt_number']);
        self::assertSame('delivered', $attempts[0]['outcome']);
        self::assertSame('host:1:abcd', $attempts[0]['worker_id']);
        self::assertEquals(202, $attempts[0]['http_status']);
        self::assertEquals(41, $attempts[0]['duration_ms']);
        self::assertSame($row['attempt_started_at'], $attempts[0]['started_at']);
        self::assertNull($attempts[0]['next_available_at']);
        self::assertSame('completed', $this->messageStatusOf($db, $id));
    }

    #[DataProvider('engines')]
    public function test_a_failure_with_attempts_left_is_scheduled_again(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        // The longest wait the first backoff step allows.
        $this->application()->instance(RandomSource::class, new FixedRandomSource);
        [$id] = $this->pending($db);
        $this->transport->willReturn(TransportResult::response(503));

        self::assertSame(DeliveryResult::Retry, $this->deliver($this->claimOne())->result);

        $row = $this->delivery($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertSame(['transient', 'http_503'], [$row['last_failure_class'], $row['last_failure_code']]);
        self::assertSame(5.0, round($this->seconds($row['available_at']) - $this->seconds($row['updated_at'])));
        $attempt = $this->attempts($db, $id)[0];
        self::assertSame('transient_failure', $attempt['outcome']);
        self::assertSame($row['available_at'], $attempt['next_available_at']);
        self::assertSame('pending', $this->messageStatusOf($db, $id));
    }

    #[DataProvider('engines')]
    public function test_the_last_failed_attempt_dead_letters_the_delivery(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db, 1, ['max_attempts' => 2]);
        $this->transport->willReturn(TransportResult::failed(TransportResultKind::Timeout), TransportResult::failed(TransportResultKind::Timeout));

        self::assertSame(DeliveryResult::Retry, $this->deliver($this->claimOne())->result);
        $this->makeDue($db, $id);
        self::assertSame(DeliveryResult::Dead, $this->deliver($this->claimOne())->result);

        $row = $this->delivery($db, $id);
        self::assertSame('dead_lettered', $row['status']);
        self::assertNotNull($row['dead_lettered_at']);
        self::assertSame('request_timeout', $row['last_failure_code']);
        self::assertEquals([1, 2], array_column($this->attempts($db, $id), 'attempt_number'));
        self::assertSame('dead_lettered', $this->messageStatusOf($db, $id));
    }

    #[DataProvider('engines')]
    public function test_a_result_for_a_lost_lease_writes_nothing(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $delivery = $this->claimOne();
        // While the request is out, the lease expires and someone else recovers it.
        $this->transport->using(function () use ($db, $id): null {
            $this->expireLease($db, $id);
            $this->recover();

            return null;
        });

        self::assertSame(DeliveryResult::Stale, $this->deliver($delivery)->result);

        self::assertSame('pending', $this->delivery($db, $id)['status']);
        self::assertSame(['abandoned'], array_column($this->attempts($db, $id), 'outcome'));
        $events = $this->published(StaleLeaseResultDiscarded::class);
        self::assertCount(1, $events);
        self::assertSame('delivered', $events[0]->observedOutcome);
        self::assertContains('warning messaging.delivery.stale_result_discarded', $this->logger->lines);
    }

    #[DataProvider('engines')]
    public function test_a_delivery_cannot_be_completed_before_its_attempt_begins(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $delivery = $this->claimOne();

        self::assertFalse($this->deliveries()->complete($this->tenant(), CompletionCommand::delivered($delivery->id, $delivery->lease, 200)));

        self::assertSame('in_flight', $this->delivery($db, $id)['status']);
    }

    /** Invariant C2: no row lock is held while waiting for the network. */
    #[DataProvider('engines')]
    public function test_nothing_is_sent_inside_a_transaction(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->pending($db, 3);
        $levels = [];
        $this->transport->using(function () use ($db, &$levels): null {
            $levels[] = [$db->transactionLevel(), $db->getPdo()->inTransaction()];

            return null;
        });

        $this->work();

        self::assertSame(array_fill(0, 3, [0, false]), $levels);
    }

    #[DataProvider('engines')]
    public function test_the_request_carries_the_envelope_and_its_identifiers(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $message = $this->text($this->delivery($db, $id)['message_id']);

        $this->deliver($this->claimOne());

        $request = $this->transport->requests()[0];
        self::assertSame('https://example.test/hook', $request->url);
        self::assertSame($message, $request->headers['webhook-id']);
        self::assertSame($id, $request->headers['webhook-delivery-id']);
        self::assertSame('1', $request->headers['webhook-attempt']);
        self::assertSame('order.placed', $request->headers['webhook-event-type']);
        self::assertStringContainsString('"id":"'.$message.'"', $request->body);
        self::assertSame([5, 15], [$request->connectTimeoutSeconds, $request->timeoutSeconds]);
    }

    /** The lease may have been shortened after the endpoint was saved. */
    #[DataProvider('engines')]
    public function test_a_timeout_that_no_longer_fits_the_lease_is_cut(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $endpoint = $this->insertEndpoint($db, ['timeout_seconds' => 60]);
        $this->pending($db, 2, endpoint: $endpoint);

        $this->work();

        self::assertSame([25, 25], array_map(static fn (TransportRequest $r): int => $r->timeoutSeconds, $this->transport->requests()));
        self::assertCount(1, array_keys($this->logger->lines, 'warning messaging.endpoint.timeout_clamped', true));
    }
}
