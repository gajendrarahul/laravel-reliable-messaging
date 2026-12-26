<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryResult;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeadLettered;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryDeferred;
use Gajendrarahul\ReliableMessaging\Events\Outbox\MessageDeadLettered;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** A delivery that is held back for longer than delivery.max_deferral_seconds is given up on (OD-04). */
final class DeferralExpiryTest extends CircuitTestCase
{
    private const LIMIT = 604800;

    #[DataProvider('engines')]
    public function test_a_disabled_endpoint_is_given_up_on_after_the_limit(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db, ['enabled' => false]);
        [$id] = $this->pending($db, 1, $this->heldBackFor(self::LIMIT + 60, ['attempt_count' => 2, 'last_http_status' => 503]), $endpoint);

        $report = $this->deliver($this->claimOne());

        self::assertSame(DeliveryResult::Dead, $report->result);
        $row = $this->delivery($db, $id);
        self::assertSame(['dead_lettered', 'permanent', 'deferral_expired'], [$row['status'], $row['last_failure_class'], $row['last_failure_code']]);
        self::assertNotNull($row['dead_lettered_at']);
        self::assertNull($row['lease_token']);
        self::assertNull($row['last_http_status']);
        // Nothing was sent, so no attempt is used or recorded.
        self::assertEquals(2, $row['attempt_count']);
        self::assertSame([], $this->attempts($db, $id));
        self::assertSame([], $this->transport->requests());
        self::assertSame('dead_lettered', $this->messageStatusOf($db, $id));

        $events = $this->published(DeliveryDeadLettered::class);
        self::assertCount(1, $events);
        self::assertSame([$id, 'deferral_expired', 2, 'permanent'], [$events[0]->deliveryId, $events[0]->reasonCode, $events[0]->attempts, $events[0]->failureClass]);
        self::assertCount(1, $this->published(MessageDeadLettered::class));
        self::assertSame([], $this->published(DeliveryDeferred::class));
    }

    #[DataProvider('engines')]
    public function test_an_open_circuit_is_given_up_on_after_the_limit_and_not_before(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint, nextProbeIn: 300);
        [$old] = $this->pending($db, 1, $this->heldBackFor(self::LIMIT + 60), $endpoint);
        [$young] = $this->pending($db, 1, $this->heldBackFor(self::LIMIT - 60), $endpoint);
        [$new] = $this->pending($db, 1, [], $endpoint);
        $before = $this->breaker($db, $endpoint);

        $this->work();

        self::assertSame('dead_lettered', $this->delivery($db, $old)['status']);
        self::assertSame(['pending', 'pending'], [$this->delivery($db, $young)['status'], $this->delivery($db, $new)['status']]);
        // The wait is measured from the first deferral, which a later one does not move.
        self::assertEqualsWithDelta(60 - self::LIMIT, $this->secondsFromNow($this->delivery($db, $young)['deferred_since']), 5);
        self::assertEqualsWithDelta(0, $this->secondsFromNow($this->delivery($db, $new)['deferred_since']), 5);
        self::assertSame($before, $this->breaker($db, $endpoint));
    }

    /** Workers that come back after a long stop must not kill the backlog of an endpoint that works. */
    #[DataProvider('engines')]
    public function test_nothing_is_given_up_while_a_probe_is_out(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->openCircuit($db, $endpoint);
        $ids = $this->pending($db, 3, $this->heldBackFor(self::LIMIT * 2), $endpoint);
        $this->setBreaker($db, $endpoint, [
            'state' => 'half_open',
            'probe_token' => '01890000-0000-7000-8000-000000000001',
            'probe_expires_at' => gmdate('Y-m-d H:i:s', time() + 60),
        ]);

        $this->work();

        foreach ($ids as $id) {
            self::assertSame('pending', $this->delivery($db, $id)['status']);
        }

        // The probe's worker died. The next one finds the endpoint healthy and everything goes out.
        $this->setBreaker($db, $endpoint, ['probe_expires_at' => self::LONG_AGO]);
        $db->table('outbox_deliveries')->update(['available_at' => self::LONG_AGO]);
        $this->transport->using(static fn (): TransportResult => TransportResult::response(200));
        $this->work();

        foreach ($ids as $id) {
            self::assertSame('delivered', $this->delivery($db, $id)['status']);
        }
    }

    #[DataProvider('engines')]
    public function test_an_attempt_starts_the_wait_again(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        [$id] = $this->pending($db, 1, $this->heldBackFor(self::LIMIT * 2), $endpoint);
        $this->transport->willReturn(TransportResult::response(503));

        $this->deliver($this->claimOne());

        $row = $this->delivery($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertNull($row['deferred_since']);
    }

    #[DataProvider('engines')]
    public function test_a_replayed_delivery_gets_the_whole_limit_again(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db, ['enabled' => false]);
        [$id] = $this->pending($db, 1, $this->heldBackFor(self::LIMIT + 60), $endpoint);
        $this->deliver($this->claimOne());

        self::assertSame('dead_lettered', $this->delivery($db, $id)['status']);
        self::assertTrue($db->transaction(fn (): bool => $this->deliveries()->replay($this->tenant(), new DeliveryId($id), 12, 0)));
        self::assertNull($this->delivery($db, $id)['deferred_since']);

        self::assertSame(DeliveryResult::Deferred, $this->deliver($this->claimOne())->result);
        self::assertSame('pending', $this->delivery($db, $id)['status']);
    }

    #[DataProvider('engines')]
    public function test_a_tenant_that_cannot_be_reached_does_not_count_towards_the_limit(string $server): void
    {
        $db = $this->circuitDatabase($server);
        [$id] = $this->pending($db);
        $claimed = $this->claimOne();

        self::assertTrue($this->deliveries()->release($this->tenant(), $claimed->id, $claimed->lease, 60, DeferReason::TenantUnavailable));

        self::assertEquals(1, $this->delivery($db, $id)['deferral_count']);
        self::assertNull($this->delivery($db, $id)['deferred_since']);
    }

    #[DataProvider('engines')]
    public function test_a_lost_lease_writes_nothing(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db, ['enabled' => false]);
        [$id] = $this->pending($db, 1, $this->heldBackFor(self::LIMIT + 60), $endpoint);
        $claimed = $this->claimOne();
        $db->table('outbox_deliveries')->where('id', $id)->update(['lease_token' => '01890000-0000-7000-8000-000000000001']);
        $before = $this->delivery($db, $id);

        self::assertSame(DeliveryResult::Skipped, $this->deliver($claimed)->result);
        self::assertSame($before, $this->delivery($db, $id));
        self::assertSame([], $this->published(DeliveryDeadLettered::class));
    }

    #[DataProvider('engines')]
    public function test_a_started_attempt_cannot_expire(string $server): void
    {
        $db = $this->circuitDatabase($server);
        [$id] = $this->pending($db);
        $claimed = $this->claimOne();
        $this->deliveries()->beginAttempt($this->tenant(), $claimed->id, $claimed->lease, 60);
        $db->table('outbox_deliveries')->where('id', $id)->update(['deferred_since' => self::LONG_AGO]);

        self::assertFalse($this->deliveries()->expireDeferred($this->tenant(), $claimed->id, $claimed->lease, self::LIMIT, FailureClass::Permanent, 'deferral_expired'));
        self::assertSame('in_flight', $this->delivery($db, $id)['status']);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function heldBackFor(int $seconds, array $values = []): array
    {
        return $values + ['deferral_count' => 3, 'deferred_since' => gmdate('Y-m-d H:i:s', time() - $seconds)];
    }
}
