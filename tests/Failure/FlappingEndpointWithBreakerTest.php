<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResultKind;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitClosed;
use Gajendrarahul\ReliableMessaging\Events\Circuit\CircuitOpened;
use Gajendrarahul\ReliableMessaging\Tests\Support\CircuitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** FI-8 with the breaker on: an endpoint that keeps going up and down. */
final class FlappingEndpointWithBreakerTest extends CircuitTestCase
{
    private const DELIVERIES = 60;

    private const MAX_ATTEMPTS = 4;

    private const MAX_ROUNDS = 600;

    #[DataProvider('engines')]
    public function test_the_circuit_opens_and_closes_and_every_delivery_still_ends_within_its_attempts(string $server): void
    {
        $db = $this->circuitDatabase($server);
        $endpoint = $this->insertEndpoint($db);
        $this->pending($db, self::DELIVERIES, ['max_attempts' => self::MAX_ATTEMPTS], $endpoint);
        $random = new Randomizer(new Mt19937(7));
        // Mostly down, sometimes up, so that it opens, and probes now and then get through.
        $this->transport->using(static fn (): TransportResult => match ($random->getInt(1, 10)) {
            1, 2, 3 => TransportResult::response(200),
            4, 5, 6 => TransportResult::response(503),
            7 => TransportResult::response(429, retryAfterRaw: '30'),
            8 => TransportResult::failed(TransportResultKind::Timeout),
            default => TransportResult::failed(TransportResultKind::ConnectFailed),
        });

        $rounds = 0;

        while ($db->table('outbox_deliveries')->where('status', 'pending')->exists()) {
            self::assertLessThan(self::MAX_ROUNDS, ++$rounds, 'The backlog never drained.');

            // Time passes: waiting deliveries are due, and so is the next probe.
            $db->table('outbox_deliveries')->where('status', 'pending')->update(['available_at' => self::LONG_AGO]);
            $this->setBreaker($db, $endpoint, ['next_probe_at' => gmdate('Y-m-d H:i:s', time() - 5)]);
            $db->table('outbox_circuit_breakers')->where('state', 'half_open')->update(['probe_expires_at' => self::LONG_AGO]);
            $db->table('outbox_circuit_breakers')->where('state', 'closed')->update(['next_probe_at' => null]);
            $this->work();
        }

        $attempts = 0;
        $statuses = [];

        foreach ($db->table('outbox_deliveries')->pluck('id')->all() as $id) {
            $id = $this->text($id);
            $row = $this->delivery($db, $id);
            $statuses[$this->text($row['status'])] = true;
            self::assertLessThanOrEqual(self::MAX_ATTEMPTS, $this->number($row['attempt_count']));
            self::assertCount($this->number($row['attempt_count']), $this->attempts($db, $id));
            $attempts += $this->number($row['attempt_count']);
        }

        ksort($statuses);
        self::assertSame(['dead_lettered', 'delivered'], array_keys($statuses));
        self::assertCount($attempts, $this->transport->requests(), 'every request is an attempt, and every attempt a request');
        self::assertGreaterThanOrEqual(1, count($this->published(CircuitOpened::class)), 'the circuit opened');
        self::assertGreaterThanOrEqual(1, count($this->published(CircuitClosed::class)), 'and closed again');
        self::assertGreaterThan(0, $this->number($db->table('outbox_deliveries')->sum('deferral_count')), 'and held deliveries back');
        self::assertSame(0, $db->table('outbox_messages')->where('status', 'pending')->count());
    }
}
