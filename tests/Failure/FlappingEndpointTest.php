<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResultKind;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * FI-8, short form: an endpoint that keeps going up and down. The breaker is off
 * here so that this tests retries alone; FlappingEndpointWithBreakerTest has it on.
 */
final class FlappingEndpointTest extends DispatchTestCase
{
    private const DELIVERIES = 60;

    private const MAX_ATTEMPTS = 4;

    #[DataProvider('engines')]
    public function test_everything_ends_up_delivered_or_dead_lettered_within_its_attempts(string $server): void
    {
        config()->set('reliable-messaging.circuit_breaker.enabled', false);
        $db = $this->dispatchDatabase($server);
        $this->pending($db, self::DELIVERIES, ['max_attempts' => self::MAX_ATTEMPTS]);
        $random = new Randomizer(new Mt19937(7));
        $this->transport->using(static fn (): TransportResult => match ($random->getInt(1, 10)) {
            1, 2, 3 => TransportResult::response(200),
            4, 5, 6 => TransportResult::response(503),
            7 => TransportResult::response(429, retryAfterRaw: '30'),
            8 => TransportResult::failed(TransportResultKind::Timeout),
            default => TransportResult::failed(TransportResultKind::ConnectFailed),
        });

        // One round for each attempt a delivery may have, and one to spare. Time
        // is moved on by making every waiting delivery due.
        for ($round = 0; $round <= self::MAX_ATTEMPTS; $round++) {
            $db->table('outbox_deliveries')->where('status', 'pending')->update(['available_at' => self::LONG_AGO]);
            $this->work();
        }

        $statuses = [];
        $attempts = 0;

        foreach ($db->table('outbox_deliveries')->pluck('id')->all() as $id) {
            $id = $this->text($id);
            $row = $this->delivery($db, $id);
            $statuses[$this->text($row['status'])] = true;
            self::assertLessThanOrEqual(self::MAX_ATTEMPTS, (int) $this->text($row['attempt_count']));
            self::assertCount((int) $this->text($row['attempt_count']), $this->attempts($db, $id));
            $attempts += (int) $this->text($row['attempt_count']);
        }

        ksort($statuses);
        self::assertSame(['dead_lettered', 'delivered'], array_keys($statuses));
        self::assertCount($attempts, $this->transport->requests());
        self::assertSame(0, $db->table('outbox_messages')->where('status', 'pending')->count());
    }
}
