<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class BeginAttemptTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_it_counts_the_attempt_and_numbers_it(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $delivery = $this->claimOne();

        self::assertSame(1, $this->deliveries()->beginAttempt($this->tenant(), $delivery->id, $delivery->lease, 60));
        self::assertSame(2, $this->deliveries()->beginAttempt($this->tenant(), $delivery->id, $delivery->lease, 60));

        $row = $this->delivery($db, $id);
        self::assertEquals(2, $row['attempt_count']);
        self::assertNotNull($row['attempt_started_at']);
        self::assertNotNull($row['last_attempt_at']);
    }

    /** Waiting in a claimed batch must not eat into the time allowed for sending. */
    #[DataProvider('engines')]
    public function test_it_renews_the_lease_so_recovery_leaves_it_alone(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $delivery = $this->claimOne();
        $this->expireLease($db, $id);

        $this->deliveries()->beginAttempt($this->tenant(), $delivery->id, $delivery->lease, 90);

        $row = $this->delivery($db, $id);
        self::assertSame(90.0, round($this->seconds($row['lease_expires_at']) - $this->seconds($row['attempt_started_at'])));
        self::assertTrue($this->recover()->isEmpty());
        self::assertSame('in_flight', $this->delivery($db, $id)['status']);
    }

    #[DataProvider('engines')]
    public function test_it_changes_nothing_without_the_current_lease(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $delivery = $this->claimOne();
        $before = $this->delivery($db, $id);

        self::assertNull($this->deliveries()->beginAttempt($this->tenant(), $delivery->id, new LeaseToken(Uuid::uuid4()->toString()), 60));
        self::assertNull($this->deliveries()->beginAttempt($this->tenant('other'), $delivery->id, $delivery->lease, 60));

        self::assertSame($before, $this->delivery($db, $id));
    }
}
