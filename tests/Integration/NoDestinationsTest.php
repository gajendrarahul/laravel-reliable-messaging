<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Tests\Support\EndpointTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;

final class NoDestinationsTest extends EndpointTestCase
{
    #[DataProvider('engines')]
    public function test_a_message_nobody_subscribes_to_is_kept_and_already_complete(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $this->createEndpoint('invoices', ['invoice.*']);

        $recorded = $this->recordInTransaction($db, new SampleEvent);

        self::assertSame(MessageStatus::NoDestinations, $recorded->status);
        self::assertSame(0, $recorded->deliveryCount);
        self::assertNotNull($this->storedMessage($db)['completed_at']);
        self::assertSame(0, $db->table('outbox_deliveries')->count());
    }
}
