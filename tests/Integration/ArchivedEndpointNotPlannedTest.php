<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;

final class ArchivedEndpointNotPlannedTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_an_archived_endpoint_gets_nothing(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $endpoint = $this->createEndpoint();
        $this->endpoints()->archive($this->tenant(), $endpoint->id, 'user:1', 'gone');

        $this->recordInTransaction($db, new SampleEvent);

        self::assertSame(0, $db->table('outbox_deliveries')->count());
    }
}
