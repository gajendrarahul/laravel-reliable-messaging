<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use PHPUnit\Framework\Attributes\DataProvider;

/** Invariant C5: when the last deliveries of a message finish together, one of them settles it. */
final class SettleRaceTest extends DispatchTestCase
{
    private const MESSAGES = 50;

    private const ENDPOINTS = 50;

    #[DataProvider('engines')]
    public function test_every_message_of_a_wide_fan_out_ends_up_completed(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $endpoints = [];
        for ($i = 0; $i < self::ENDPOINTS; $i++) {
            $endpoints[] = $this->insertEndpoint($db);
        }
        for ($i = 0; $i < self::MESSAGES; $i++) {
            $message = $this->insertMessage($db);
            foreach ($endpoints as $endpoint) {
                $this->insertDelivery($db, $message, $endpoint);
            }
        }

        $results = WorkerProcesses::run(10, 'work', $server, '{"batch":5}');

        $sent = [];
        foreach ($results as $result) {
            self::assertArrayNotHasKey('error', $result, json_encode($result, JSON_THROW_ON_ERROR));
            self::assertIsArray($result['sent']);
            self::assertIsArray($result['results']);
            self::assertSame([], array_diff(array_keys($result['results']), ['delivered']), json_encode($result['results'], JSON_THROW_ON_ERROR));
            array_push($sent, ...array_filter($result['sent'], is_string(...)));
        }

        $total = self::MESSAGES * self::ENDPOINTS;
        self::assertCount($total, $sent);
        self::assertCount($total, array_unique($sent), 'Nothing was sent twice.');
        self::assertSame($total, $db->table('outbox_deliveries')->where('status', 'delivered')->count());
        // Without any help from the recovery sweep.
        self::assertSame(self::MESSAGES, $db->table('outbox_messages')->where('status', 'completed')->count());
    }
}
