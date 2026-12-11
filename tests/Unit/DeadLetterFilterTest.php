<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterCursor;
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Domain\Shared\DeliveryId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeadLetterFilterTest extends TestCase
{
    public function test_an_empty_filter_has_no_conditions(): void
    {
        self::assertSame([], (new DeadLetterFilter)->toArray());
    }

    public function test_it_keeps_what_was_given(): void
    {
        $filter = new DeadLetterFilter(
            endpointId: new EndpointId('0193b7c4-0000-7000-8000-000000000003'),
            eventType: 'order.placed',
            failureClass: FailureClass::Transient,
            failureCode: 'http_503',
            // Any date object will do, as in the documented example.
            since: new \DateTime('2026-12-10 00:00:00', new \DateTimeZone('UTC')),
            aggregateType: 'order',
            aggregateId: '42',
        );

        self::assertSame([
            'endpoint_id' => '0193b7c4-0000-7000-8000-000000000003',
            'event_type' => 'order.placed',
            'failure_class' => 'transient',
            'failure_code' => 'http_503',
            'since' => '2026-12-10T00:00:00.000+00:00',
            'aggregate_type' => 'order',
            'aggregate_id' => '42',
        ], $filter->toArray());
    }

    /**
     * @return array<string, array{\Closure(): DeadLetterFilter}>
     */
    public static function invalid(): array
    {
        $noon = new \DateTimeImmutable('2026-12-11 12:00:00');

        return [
            'an empty event type' => [static fn (): DeadLetterFilter => new DeadLetterFilter(eventType: '')],
            'an overlong failure code' => [static fn (): DeadLetterFilter => new DeadLetterFilter(failureCode: str_repeat('x', 192))],
            'an aggregate type alone' => [static fn (): DeadLetterFilter => new DeadLetterFilter(aggregateType: 'order')],
            'an aggregate id alone' => [static fn (): DeadLetterFilter => new DeadLetterFilter(aggregateId: '42')],
            'a time range that ends before it starts' => [static fn (): DeadLetterFilter => new DeadLetterFilter(since: $noon, until: $noon->modify('-1 hour'))],
            'an empty time range' => [static fn (): DeadLetterFilter => new DeadLetterFilter(since: $noon, until: $noon)],
        ];
    }

    /**
     * @param  \Closure(): DeadLetterFilter  $make
     */
    #[DataProvider('invalid')]
    public function test_a_filter_that_makes_no_sense_is_refused(\Closure $make): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $make();
    }

    public function test_a_cursor_survives_the_round_trip_to_the_microsecond(): void
    {
        $cursor = new DeadLetterCursor(
            new \DateTimeImmutable('2026-12-11 10:11:12.123456', new \DateTimeZone('UTC')),
            new DeliveryId('0193b7c4-0000-7000-8000-000000000002'),
        );
        $decoded = DeadLetterCursor::decode($cursor->encode());

        self::assertEquals($cursor, $decoded);
        self::assertSame('123456', $decoded->deadLetteredAt->format('u'));
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]+\z/', $cursor->encode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notCursors(): array
    {
        return [
            'empty' => [''],
            'not base64' => ['%%%'],
            'other text' => [base64_encode('hello')],
            'a bad time' => [base64_encode('yesterday|0193b7c4-0000-7000-8000-000000000002')],
            'a bad id' => [base64_encode('2026-12-11 10:11:12.123456|1 OR 1=1')],
        ];
    }

    #[DataProvider('notCursors')]
    public function test_something_else_is_not_a_cursor(string $text): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DeadLetterCursor::decode($text);
    }
}
