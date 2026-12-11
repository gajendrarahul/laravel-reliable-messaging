<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Contracts\RandomSource;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryAttemptFailed;
use Gajendrarahul\ReliableMessaging\Events\Outbox\DeliveryRetryScheduled;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\FixedRandomSource;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/** The next attempt is scheduled in database time, within the backoff's bounds. */
final class RetryScheduleTest extends DispatchTestCase
{
    /** The defaults: 5 s doubling. */
    private const CEILINGS = [5, 10, 20, 40, 80];

    #[DataProvider('engines')]
    public function test_the_longest_possible_wait_doubles_with_each_attempt(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->application()->instance(RandomSource::class, new FixedRandomSource(largest: true));
        [$id] = $this->pending($db);

        foreach (self::CEILINGS as $ceiling) {
            self::assertSame($ceiling, $this->failOnce($db, $id));
        }

        self::assertSame(
            self::CEILINGS,
            array_map(static fn (DeliveryRetryScheduled $e): int => $e->delaySeconds, $this->published(DeliveryRetryScheduled::class)),
        );
    }

    #[DataProvider('engines')]
    public function test_the_shortest_possible_wait_is_one_second(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->application()->instance(RandomSource::class, new FixedRandomSource(largest: false));
        [$id] = $this->pending($db);

        self::assertSame(1, $this->failOnce($db, $id));
        self::assertSame(1, $this->failOnce($db, $id));
    }

    #[DataProvider('engines')]
    public function test_the_real_random_source_stays_within_the_bounds(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);

        foreach (self::CEILINGS as $ceiling) {
            $delay = $this->failOnce($db, $id);
            self::assertGreaterThanOrEqual(1, $delay);
            self::assertLessThanOrEqual($ceiling, $delay);
        }
    }

    #[DataProvider('engines')]
    public function test_the_failure_is_announced_before_the_retry(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        [$id] = $this->pending($db);
        $this->failOnce($db, $id);

        self::assertSame(
            [DeliveryAttemptFailed::class, DeliveryRetryScheduled::class],
            array_map(static fn (object $e): string => $e::class, $this->events->published),
        );
        $scheduled = $this->published(DeliveryRetryScheduled::class)[0];
        self::assertSame([$id, 1, 'correlation'], [$scheduled->deliveryId, $scheduled->attempt, $scheduled->correlationId]);
    }

    /**
     * @phpstan-impure
     *
     * @return int how many seconds from now the next attempt is due
     */
    private function failOnce(Connection $db, string $id): int
    {
        $this->makeDue($db, $id);
        $this->transport->willReturn(TransportResult::response(503));
        $this->deliver($this->claimOne());

        $row = $this->delivery($db, $id);
        self::assertSame('pending', $row['status']);

        return (int) round($this->seconds($row['available_at']) - $this->seconds($row['updated_at']));
    }
}
