<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Concurrency;

use Gajendrarahul\ReliableMessaging\Domain\Delivery\LeasedDelivery;
use Gajendrarahul\ReliableMessaging\Tests\Support\DispatchTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\WorkerProcesses;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;

/** A claim skips rows another claim has locked instead of waiting for them. */
final class NoBlockingTest extends DispatchTestCase
{
    #[DataProvider('engines')]
    public function test_a_second_claim_goes_ahead_while_the_first_is_still_open(string $server): void
    {
        $db = $this->dispatchDatabase($server);
        $this->pending($db, 20);
        $other = null;
        $db->listen(function (QueryExecuted $query) use ($db, $server, &$other): void {
            if ($other === null && $db->transactionLevel() > 0 && str_contains($query->sql, 'SKIP LOCKED')) {
                $other = WorkerProcesses::run(1, 'claim-once', $server, '{"batch":10}')[0];
            }
        });

        $first = array_map(static fn (LeasedDelivery $d): string => $d->id->value, $this->claim(10)->deliveries);

        self::assertIsArray($other);
        self::assertArrayNotHasKey('error', $other, json_encode($other, JSON_THROW_ON_ERROR));
        self::assertIsArray($other['claimed']);
        $second = array_filter($other['claimed'], is_string(...));
        self::assertCount(10, $first);
        self::assertCount(10, $second);
        self::assertSame([], array_intersect($first, $second));
        self::assertLessThan(200, $other['ms'], 'The second claim waited for the first.');
    }
}
