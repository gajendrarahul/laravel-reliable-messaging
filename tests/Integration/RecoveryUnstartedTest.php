<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryCounts;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryLeaseExpired;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RecoveryUnstartedTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_an_expired_lease_that_never_started_is_released_without_using_an_attempt(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$expired, $live] = $this->pending($db, 2);
        $this->claim(2, 'dead-worker');
        $this->expireLease($db, $expired);

        $counts = $this->recover();

        self::assertSame(['default' => ['released' => 1, 'retried' => 0, 'dead' => 0, 'settled' => 0]], $counts->byTenant());
        $row = $this->delivery($db, $expired);
        self::assertSame(['pending', null, null], [$row['status'], $row['lease_token'], $row['claimed_at']]);
        self::assertEquals(0, $row['attempt_count']);
        self::assertSame([], $this->attempts($db, $expired));
        self::assertSame('in_flight', $this->delivery($db, $live)['status']);

        $events = $this->published(DeliveryLeaseExpired::class);
        self::assertCount(1, $events);
        self::assertFalse($events[0]->attemptStarted);
        self::assertSame('dead-worker', $events[0]->previousWorkerId);
        self::assertSame($expired, $events[0]->deliveryId);
    }

    #[DataProvider('engines')]
    public function test_it_works_through_more_than_one_batch_up_to_the_limit(string $server): void
    {
        config()->set('reliable-messaging.delivery.recovery_batch', 3);
        $db = $this->dispatchDatabase($server);
        $this->pending($db, 10);
        $this->claim(10);
        $db->table('outbox_deliveries')->update(['lease_expires_at' => self::LONG_AGO]);

        self::assertSame(8, $this->recover(new RecoveryRequest(8))->total(RecoveryCounts::RELEASED));
        self::assertSame(2, $this->recover()->total(RecoveryCounts::RELEASED));
    }

    #[DataProvider('engines')]
    public function test_a_tenant_filter_leaves_other_tenants_leased(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$a] = $this->pending($db, 1, ['tenant_id' => 'a']);
        [$b] = $this->pending($db, 1, ['tenant_id' => 'b']);
        $this->claim();
        $db->table('outbox_deliveries')->update(['lease_expires_at' => self::LONG_AGO]);

        $this->recover(new RecoveryRequest(100, ['a']));

        self::assertSame('pending', $this->delivery($db, $a)['status']);
        self::assertSame('in_flight', $this->delivery($db, $b)['status']);
    }

    #[DataProvider('engines')]
    public function test_a_dry_run_reports_and_changes_nothing(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $this->claimOne();
        $this->expireLease($db, $id);
        $before = $this->delivery($db, $id);

        $counts = $this->recover(new RecoveryRequest(100, dryRun: true));

        self::assertSame(1, $counts->total(RecoveryCounts::RELEASED));
        self::assertSame($before, $this->delivery($db, $id));
        self::assertSame([], $this->published(DeliveryLeaseExpired::class));
    }
}
