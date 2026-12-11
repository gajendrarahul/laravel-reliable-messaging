<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContext;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;
use Gajendrarahul\ReliableMessaging\Laravel\MessagingManager;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use Gajendrarahul\ReliableMessaging\Tests\Support\TestServers;
use PHPUnit\Framework\Attributes\DataProvider;

final class MessagingFacadeTest extends RecordingTestCase
{
    #[DataProvider('engines')]
    public function test_transaction_opens_on_the_connection_that_record_uses(string $server): void
    {
        $this->recordingDatabase($server);
        $configured = $this->defineConnection('messaging', TestServers::connection($server));
        config()->set('reliable-messaging.database.connection', 'messaging');

        $result = Messaging::transaction(function () use ($configured): string {
            self::assertSame(1, $configured->transactionLevel());
            Messaging::record(new SampleEvent);

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(1, $configured->table('outbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_transaction_rolls_back_and_rethrows(string $server): void
    {
        $db = $this->recordingDatabase($server);

        $messaging = $this->application()->make(MessagingManager::class);

        try {
            $messaging->transaction(function () use ($messaging): void {
                $messaging->record(new SampleEvent);
                $this->declinePayment();
            });
            self::fail('Expected the exception to be rethrown.');
        } catch (\DomainException) {
        }

        self::assertSame(0, $db->table('outbox_messages')->count());
    }

    #[DataProvider('engines')]
    public function test_with_context_links_the_messages_recorded_inside_it(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $context = new MessageContext('request-7', 'cause-7');

        Messaging::withContext($context, function () use ($context): void {
            self::assertSame($context, Messaging::context());
            Messaging::transaction(function (): void {
                Messaging::record(new SampleEvent);
                Messaging::record(new SampleEvent(aggregateId: '43'));
            });
        });

        self::assertSame(
            ['request-7', 'request-7'],
            $db->table('outbox_messages')->pluck('correlation_id')->all(),
        );
    }

    private function declinePayment(): void
    {
        throw new \DomainException('payment declined');
    }

    public function test_outside_a_context_each_call_gets_a_fresh_correlation_id(): void
    {
        self::assertNotSame(Messaging::context()->correlationId, Messaging::context()->correlationId);
        self::assertNull(Messaging::context()->causationId);
    }
}
