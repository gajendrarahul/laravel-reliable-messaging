<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;

final class PlanningDeterminismTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_the_same_endpoints_give_the_same_destinations_every_time(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $expected = [];

        foreach (['e', 'b', 'd', 'a', 'c'] as $name) {
            $expected[] = $this->createEndpoint($name)->id->value;
        }
        sort($expected);

        $first = $this->recordInTransaction($db, new SampleEvent)->messageId;
        $second = $this->recordInTransaction($db, new SampleEvent)->messageId;

        foreach ([$first, $second] as $message) {
            self::assertSame(
                $expected,
                $db->table('outbox_deliveries')->where('message_id', $message)->orderBy('endpoint_id')->pluck('endpoint_id')->all(),
            );
        }
    }
}
