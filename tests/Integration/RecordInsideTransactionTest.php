<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContext;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContextStack;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;

final class RecordInsideTransactionTest extends RecordingTestCase
{
    #[DataProvider('engines')]
    public function test_the_message_is_stored_with_the_business_data(string $server): void
    {
        $db = $this->recordingDatabase($server);
        config()->set('app.name', 'My Shop');

        $recorded = $db->transaction(function () use ($db) {
            $db->table('orders')->insert(['id' => 42]);

            return $this->recorder()->record(new SampleEvent);
        });

        $row = $this->storedMessage($db);
        self::assertSame($recorded->messageId, $row['id']);
        self::assertSame('default', $recorded->tenantId);
        self::assertFalse($recorded->duplicate);
        self::assertSame(0, $recorded->deliveryCount);
        self::assertSame(MessageStatus::NoDestinations, $recorded->status);
        self::assertSame('my-shop', $row['producer']);
        self::assertSame('order.placed', $row['event_type']);
        self::assertSame('{"id":42}', $row['payload']);
        self::assertSame(hash('sha256', '{"id":42}'), $row['payload_hash']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-7/', $recorded->messageId);
        self::assertIsString($row['correlation_id']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-7/', $row['correlation_id']);
        self::assertNull($row['causation_id']);
        self::assertNull($row['metadata']);
        self::assertSame(1, $db->table('orders')->count());
    }

    #[DataProvider('engines')]
    public function test_messages_inherit_the_surrounding_context(string $server): void
    {
        $db = $this->recordingDatabase($server);
        $contexts = $this->application()->make(MessageContextStack::class);

        $contexts->run(new MessageContext('request-1', 'inbox-9'), fn () => $this->recordInTransaction($db, new SampleEvent));

        $row = $this->storedMessage($db);
        self::assertSame('request-1', $row['correlation_id']);
        self::assertSame('inbox-9', $row['causation_id']);
    }

    #[DataProvider('engines')]
    public function test_options_override_the_context(string $server): void
    {
        $db = $this->recordingDatabase($server);
        config()->set('reliable-messaging.producer', 'billing');
        $contexts = $this->application()->make(MessageContextStack::class);
        $options = (new RecordOptions)
            ->withCorrelationId('explicit')
            ->withCausationId('cause')
            ->withMetadata(['source' => 'import', 'path' => 'C:\\u0000']);

        $contexts->run(new MessageContext('request-1'), fn () => $this->recordInTransaction($db, new SampleEvent, $options));

        $row = $this->storedMessage($db);
        self::assertSame('billing', $row['producer']);
        self::assertSame('explicit', $row['correlation_id']);
        self::assertSame('cause', $row['causation_id']);
        self::assertIsString($row['metadata']);
        // A literal backslash followed by "u0000" is not a NUL byte.
        self::assertEquals(['source' => 'import', 'path' => 'C:\\u0000'], json_decode($row['metadata'], true));
    }
}
