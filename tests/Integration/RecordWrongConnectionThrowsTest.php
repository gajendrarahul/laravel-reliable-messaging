<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\OutboxTransactionRequired;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use PHPUnit\Framework\Attributes\DataProvider;

final class RecordWrongConnectionThrowsTest extends RecordingTestCase
{
    #[DataProvider('engines')]
    public function test_a_transaction_on_another_connection_does_not_count(string $server): void
    {
        $db = $this->recordingDatabase($server);
        // Same database, but a separate session: its transaction cannot cover ours.
        $business = $this->defineConnection('business', TestServers::connection($server));

        try {
            $business->transaction(function () use ($business): void {
                $business->table('orders')->insert(['id' => 1]);
                $this->recorder()->record(new SampleEvent);
            });
            self::fail('Expected OutboxTransactionRequired.');
        } catch (OutboxTransactionRequired) {
        }

        self::assertSame(0, $db->table('outbox_messages')->count());
        self::assertSame(0, $db->table('orders')->count(), 'The business write rolled back too.');
    }

    #[DataProvider('engines')]
    public function test_the_connection_can_be_named_explicitly(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $business = $this->defineConnection('business', TestServers::connection($server));

        $this->recordInTransaction($business, new SampleEvent, (new RecordOptions)->onConnection('business'));

        self::assertSame(1, $db->table('outbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_the_configured_connection_wins_over_the_application_default(string $server): void
    {
        $this->recordingDatabase($server);
        $configured = $this->defineConnection('messaging', TestServers::connection($server));
        config()->set('reliable-messaging.database.connection', 'messaging');

        $this->recordInTransaction($configured, new SampleEvent);

        self::assertSame(1, $configured->table('outbox_messages')->count());
    }
}
