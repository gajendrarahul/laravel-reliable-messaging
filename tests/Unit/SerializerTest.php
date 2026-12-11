<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Message\MessageRecord;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageStatus;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;
use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;
use Gajendrarahul\ReliableMessaging\Infrastructure\Serialization\JsonMessageSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SerializerTest extends TestCase
{
    private const GOLDEN = __DIR__.'/../Fixtures/envelope/';

    public function test_unicode_slashes_and_zero_fractions_are_kept_as_written(): void
    {
        $json = (new JsonMessageSerializer)->serializePayload([
            'name' => 'Zoë ☕',
            'url' => 'https://example.test/a/b',
            'total' => 10.0,
            'items' => [1, 2],
            'note' => null,
        ]);

        self::assertSame('{"name":"Zoë ☕","url":"https://example.test/a/b","total":10.0,"items":[1,2],"note":null}', $json);
    }

    public function test_an_empty_payload_is_an_empty_object(): void
    {
        self::assertSame('{}', (new JsonMessageSerializer)->serializePayload([]));
    }

    public function test_json_serializable_objects_are_encoded_through_their_data(): void
    {
        $money = new class implements \JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                return ['cents' => 5, 'extra' => new \stdClass];
            }
        };

        self::assertSame('{"price":{"cents":5,"extra":{}}}', (new JsonMessageSerializer)->serializePayload(['price' => $money]));
    }

    /**
     * @return array<string, array{array<array-key, mixed>}>
     */
    public static function unencodable(): array
    {
        $deep = 'leaf';
        for ($i = 0; $i < 65; $i++) {
            $deep = ['a' => $deep];
        }

        $loop = [];
        $loop['self'] = &$loop;

        return [
            'top-level list' => [[1, 2]],
            'plain object' => [['value' => new \ArrayObject]],
            'stdClass' => [['value' => new \stdClass]],
            'closure' => [['value' => static fn (): int => 1]],
            'invalid UTF-8' => [['value' => "\xB1\x31"]],
            'not a number' => [['value' => NAN]],
            'deeper than 64' => [(array) $deep],
            'self reference' => [$loop],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    #[DataProvider('unencodable')]
    public function test_a_value_without_a_faithful_json_form_is_rejected(array $payload): void
    {
        $this->expectException(InvalidOutboxableEvent::class);
        $this->expectExceptionMessage('"payload"');

        (new JsonMessageSerializer)->serializePayload($payload);
    }

    public function test_64_levels_of_nesting_are_accepted(): void
    {
        $deep = 'leaf';
        for ($i = 0; $i < 64; $i++) {
            $deep = ['a' => $deep];
        }

        self::assertStringContainsString('"leaf"', (new JsonMessageSerializer)->serializePayload((array) $deep));
    }

    public function test_the_envelope_matches_the_golden_bytes(): void
    {
        $envelope = (new JsonMessageSerializer)->envelope($this->message());

        self::assertSame($this->golden('default.json'), $envelope);
    }

    public function test_the_tenant_id_is_added_only_when_enabled(): void
    {
        $envelope = (new JsonMessageSerializer(includeTenantId: true))->envelope($this->message());

        self::assertSame($this->golden('with-tenant.json'), $envelope);
    }

    private function golden(string $file): string
    {
        return rtrim((string) file_get_contents(self::GOLDEN.$file), "\n");
    }

    private function message(): MessageRecord
    {
        // Spacing and key order that re-encoding would change.
        $payload = '{"total": 10.50,"name":"Zoë / ☕"}';

        return new MessageRecord(
            id: new MessageId('0193b7c4-1111-7222-8333-444455556666'),
            tenantId: 'acme',
            producer: 'shop',
            eventType: 'order.placed',
            schemaVersion: 1,
            aggregateType: 'order',
            aggregateId: '42',
            idempotencyKey: 'order.placed:42',
            payload: $payload,
            payloadHash: hash('sha256', $payload),
            payloadBytes: strlen($payload),
            correlationId: '0193b7c4-aaaa-7bbb-8ccc-ddddeeeeffff',
            causationId: null,
            metadata: '{"never":"sent"}',
            status: MessageStatus::Pending,
            deliveryCount: 1,
            occurredAt: new \DateTimeImmutable('2026-12-11T14:45:02.123456+05:30'),
            recordedAt: new \DateTimeImmutable('2026-12-11T09:15:03+00:00'),
            completedAt: null,
        );
    }
}
