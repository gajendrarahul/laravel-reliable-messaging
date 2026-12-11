<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\DeferReason;
use Gajendrarahul\ReliableMessaging\Domain\Shared\LeaseToken;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class ReleaseTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_a_released_delivery_is_due_again_with_no_attempt_used(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $before = $this->delivery($db, $id);
        $delivery = $this->claimOne();

        self::assertTrue($this->deliveries()->release($this->tenant(), $delivery->id, $delivery->lease));

        $row = $this->delivery($db, $id);
        self::assertSame('pending', $row['status']);
        self::assertSame([null, null, null, null], [$row['lease_token'], $row['lease_expires_at'], $row['leased_by'], $row['claimed_at']]);
        self::assertSame($before['available_at'], $row['available_at']);
        self::assertEquals(0, $row['attempt_count']);
        self::assertEquals(0, $row['deferral_count']);
    }

    #[DataProvider('engines')]
    public function test_a_deferred_delivery_waits_and_counts_the_deferral(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $delivery = $this->claimOne();

        self::assertTrue($this->deliveries()->release($this->tenant(), $delivery->id, $delivery->lease, 300, DeferReason::EndpointDisabled));

        $row = $this->delivery($db, $id);
        self::assertSame(300.0, round($this->seconds($row['available_at']) - $this->seconds($row['updated_at'])));
        self::assertEquals(1, $row['deferral_count']);
        self::assertEquals(0, $row['attempt_count']);
        self::assertSame([], $this->claim()->deliveries);
    }

    #[DataProvider('engines')]
    public function test_nothing_is_released_once_the_attempt_has_begun_or_the_lease_is_gone(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $delivery = $this->claimOne();

        self::assertFalse($this->deliveries()->release($this->tenant(), $delivery->id, new LeaseToken(Uuid::uuid4()->toString())));
        $this->deliveries()->beginAttempt($this->tenant(), $delivery->id, $delivery->lease, 60);
        self::assertFalse($this->deliveries()->release($this->tenant(), $delivery->id, $delivery->lease));

        self::assertSame('in_flight', $this->delivery($db, $id)['status']);
    }
}
