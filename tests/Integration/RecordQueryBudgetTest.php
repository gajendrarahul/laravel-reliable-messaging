<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * record() runs inside the host's transaction, so its cost is fixed whatever the
 * number of endpoints: one SELECT to plan, one INSERT for the message, one for
 * all its deliveries. MySQL needs one more for a message with an idempotency
 * key, because its reply does not say reliably whether the row was inserted.
 */
final class RecordQueryBudgetTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_the_statement_count_stays_within_budget(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $lookup = $db->getDriverName() === 'mysql' ? 1 : 0;

        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            $this->createEndpoint($name, ['order.*']);
        }

        $statements = 0;
        $db->listen(function () use (&$statements): void {
            $statements++;
        });
        $count = function (SampleEvent $event) use ($db, &$statements): int {
            $statements = 0;
            $this->recordInTransaction($db, $event);

            return $statements;
        };

        self::assertSame(3, $count(new SampleEvent), 'five destinations');
        self::assertSame(2, $count(new SampleEvent(eventType: 'invoice.paid')), 'no destination');
        self::assertSame(3 + $lookup, $count(new SampleEvent(idempotencyKey: 'k')), 'new key');
        self::assertSame(3, $count(new SampleEvent(idempotencyKey: 'k')), 'duplicate');
    }
}
