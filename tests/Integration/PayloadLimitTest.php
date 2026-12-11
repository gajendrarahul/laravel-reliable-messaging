<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Integration;

use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\PayloadTooLarge;
use Gajendrarahul\ReliableMessaging\Tests\Support\RecordingTestCase;
use Gajendrarahul\ReliableMessaging\Tests\Support\SampleEvent;
use PHPUnit\Framework\Attributes\DataProvider;

final class PayloadLimitTest extends RecordingTestCase
{
    #[DataProvider('engines')]
    public function test_a_payload_at_the_default_limit_is_stored_and_one_byte_more_is_not(string $server): void
    {
        $db = $this->recordingDatabase($server);
        // {"a":"…"} is 8 bytes of wrapping.
        $largest = new SampleEvent(payload: ['a' => str_repeat('x', 262144 - 8)]);

        $this->recordInTransaction($db, $largest);

        self::assertEquals(262144, $this->storedMessage($db)['payload_bytes']);

        try {
            $this->recordInTransaction($db, new SampleEvent(payload: ['a' => str_repeat('x', 262144 - 7)]));
            self::fail('Expected PayloadTooLarge.');
        } catch (PayloadTooLarge $e) {
            self::assertStringNotContainsString('xxx', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string, SampleEvent, array<string, mixed>|null}>
     */
    public static function invalid(): array
    {
        $cases = [];

        foreach (self::engines() as $name => [$server]) {
            foreach ([
                'eventType' => [new SampleEvent(eventType: 'Order Placed'), null],
                'schemaVersion' => [new SampleEvent(schemaVersion: 0), null],
                'aggregateType' => [new SampleEvent(aggregateType: ''), null],
                'aggregateId' => [new SampleEvent(aggregateId: str_repeat('a', 192)), null],
                'idempotencyKey' => [new SampleEvent(idempotencyKey: "a\0b"), null],
                'occurredAt' => [new SampleEvent(occurredAt: new \DateTimeImmutable('0999-01-01')), null],
                'metadata' => [new SampleEvent, ['note' => "a\0b"]],
            ] as $field => [$event, $metadata]) {
                $cases["{$name} {$field}"] = [$server, $event, $metadata];
            }

            $cases["{$name} oversized metadata"] = [$server, new SampleEvent, ['note' => str_repeat('a', 8192)]];
        }

        return $cases;
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    #[DataProvider('invalid')]
    public function test_an_invalid_value_is_refused_before_it_can_break_the_transaction(string $server, SampleEvent $event, ?array $metadata): void
    {
        $db = $this->recordingDatabase($server);
        $options = $metadata === null ? null : (new RecordOptions)->withMetadata($metadata);

        $db->transaction(function () use ($db, $event, $options): void {
            try {
                $this->recorder()->record($event, $options);
                self::fail('Expected InvalidOutboxableEvent.');
            } catch (InvalidOutboxableEvent) {
            }

            $db->table('orders')->insert(['id' => 1]);
        });

        self::assertSame(1, $db->table('orders')->count());
        self::assertSame(0, $db->table('outbox_messages')->count());
    }
}
