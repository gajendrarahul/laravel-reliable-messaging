<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Inbox\IdempotencyStrategy;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxKeys;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The key says "this is the same message": it comes from where the source says and from nowhere else. */
final class IdempotencyKeyDerivationTest extends TestCase
{
    /**
     * @param  array<string, string>  $headers
     */
    private static function request(string $body = '{}', array $headers = []): InboundRequest
    {
        return new InboundRequest('example.test', '/webhooks/s', [], $headers, $body);
    }

    private static function source(IdempotencyStrategy $strategy, string $where = ''): SourceDefinition
    {
        return new SourceDefinition('s', idempotency: $strategy, idempotencyWhere: $where);
    }

    public function test_a_header_gives_its_value(): void
    {
        $key = InboxKeys::idempotencyKey(self::source(IdempotencyStrategy::Header, 'webhook-id'), self::request(headers: ['webhook-id' => 'msg_1']), null);

        self::assertSame('msg_1', $key);
    }

    public function test_a_missing_or_empty_header_gives_no_key(): void
    {
        $source = self::source(IdempotencyStrategy::Header, 'webhook-id');

        self::assertNull(InboxKeys::idempotencyKey($source, self::request(), null));
        self::assertNull(InboxKeys::idempotencyKey($source, self::request(headers: ['webhook-id' => '']), null));
        self::assertNull(InboxKeys::idempotencyKey($source, self::request(headers: ['webhook-id' => '   ']), null));
    }

    public function test_the_header_is_not_confused_with_another(): void
    {
        $key = InboxKeys::idempotencyKey(
            self::source(IdempotencyStrategy::Header, 'webhook-id'),
            self::request(headers: ['x-webhook-id' => 'other', 'webhook-timestamp' => '1']),
            null,
        );

        self::assertNull($key);
    }

    public function test_a_payload_path_gives_a_string_or_a_whole_number(): void
    {
        $source = self::source(IdempotencyStrategy::PayloadPath, 'data.object.id');

        self::assertSame('ch_1', InboxKeys::idempotencyKey($source, self::request(), ['data' => ['object' => ['id' => 'ch_1']]]));
        self::assertSame('42', InboxKeys::idempotencyKey($source, self::request(), ['data' => ['object' => ['id' => 42]]]));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unusableValues(): array
    {
        return [
            'missing' => [['data' => []]],
            'null' => [['data' => ['object' => ['id' => null]]]],
            'a float' => [['data' => ['object' => ['id' => 1.5]]]],
            'a boolean' => [['data' => ['object' => ['id' => true]]]],
            'an array' => [['data' => ['object' => ['id' => ['a']]]]],
            'a string where an object is expected' => [['data' => 'x']],
            'empty' => [['data' => ['object' => ['id' => '']]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('unusableValues')]
    public function test_a_payload_path_that_does_not_lead_to_an_id_gives_no_key(array $payload): void
    {
        self::assertNull(InboxKeys::idempotencyKey(self::source(IdempotencyStrategy::PayloadPath, 'data.object.id'), self::request(), $payload));
    }

    public function test_no_payload_gives_no_key_for_a_payload_path(): void
    {
        self::assertNull(InboxKeys::idempotencyKey(self::source(IdempotencyStrategy::PayloadPath, 'id'), self::request(), null));
    }

    public function test_a_body_hash_is_the_sha256_of_the_exact_body(): void
    {
        $source = self::source(IdempotencyStrategy::BodyHash);
        $a = InboxKeys::idempotencyKey($source, self::request('{"a":1}'), ['a' => 1]);
        $b = InboxKeys::idempotencyKey($source, self::request('{"a": 1}'), ['a' => 1]);

        self::assertSame(hash('sha256', '{"a":1}'), $a);
        self::assertNotSame($a, $b, 'the same data written differently is another body');
        self::assertSame(64, strlen((string) $a));
    }

    public function test_a_key_that_does_not_fit_the_column_gives_no_key(): void
    {
        $source = self::source(IdempotencyStrategy::Header, 'webhook-id');

        self::assertSame(str_repeat('a', 191), InboxKeys::idempotencyKey($source, self::request(headers: ['webhook-id' => str_repeat('a', 191)]), null));
        self::assertNull(InboxKeys::idempotencyKey($source, self::request(headers: ['webhook-id' => str_repeat('a', 192)]), null));
    }

    public function test_a_key_with_control_characters_or_bad_utf8_gives_no_key(): void
    {
        $source = self::source(IdempotencyStrategy::Header, 'webhook-id');

        foreach (["a\nb", "a\x00b", "a\x7Fb", "a\xC3\x28b"] as $value) {
            self::assertNull(InboxKeys::idempotencyKey($source, self::request(headers: ['webhook-id' => $value]), null), bin2hex($value));
        }
    }

    public function test_surrounding_space_is_dropped_and_the_rest_is_kept_as_sent(): void
    {
        $key = InboxKeys::idempotencyKey(self::source(IdempotencyStrategy::Header, 'webhook-id'), self::request(headers: ['webhook-id' => ' Msg_ABC ']), null);

        self::assertSame('Msg_ABC', $key, 'case matters: the column compares bytes');
    }
}
