<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;

final class DisabledEndpointStillPlannedTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_disabling_an_endpoint_does_not_lose_its_messages(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $endpoint = $this->createEndpoint();
        $this->endpoints()->disable($this->tenant(), $endpoint->id, 'user:1');

        $this->recordInTransaction($db, new SampleEvent);

        self::assertSame(['pending'], $db->table('outbox_deliveries')->pluck('status')->all());
    }
}
