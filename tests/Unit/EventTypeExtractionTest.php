<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxKeys;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ValueFrom;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ValueLocation;
use PHPUnit\Framework\TestCase;

/** The event type only chooses a processor; one that cannot be stored is "no event type", not an error. */
final class EventTypeExtractionTest extends TestCase
{
    /**
     * @param  array<string, string>  $headers
     */
    private static function request(array $headers = []): InboundRequest
    {
        return new InboundRequest('example.test', '/webhooks/s', [], $headers, '{}');
    }

    private static function source(?ValueLocation $location): SourceDefinition
    {
        return new SourceDefinition('s', eventType: $location);
    }

    public function test_a_source_without_an_event_type_has_none(): void
    {
        self::assertNull(InboxKeys::eventType(self::source(null), self::request(['x-event' => 'a.b']), ['type' => 'a.b']));
    }

    public function test_it_is_read_from_the_payload(): void
    {
        $source = self::source(new ValueLocation(ValueFrom::PayloadPath, 'event.name'));

        self::assertSame('invoice.paid', InboxKeys::eventType($source, self::request(), ['event' => ['name' => 'invoice.paid']]));
    }

    public function test_it_is_read_from_a_header(): void
    {
        $source = self::source(new ValueLocation(ValueFrom::Header, 'x-event'));

        self::assertSame('invoice.paid', InboxKeys::eventType($source, self::request(['x-event' => 'invoice.paid']), null));
    }

    public function test_a_provider_name_is_kept_as_sent(): void
    {
        $source = self::source(new ValueLocation(ValueFrom::PayloadPath, 'type'));

        // Routing compares exact strings, so the sender's own spelling is kept.
        self::assertSame('Payment_Intent:Succeeded', InboxKeys::eventType($source, self::request(), ['type' => 'Payment_Intent:Succeeded']));
    }

    public function test_a_missing_or_unusable_value_is_no_event_type(): void
    {
        $source = self::source(new ValueLocation(ValueFrom::PayloadPath, 'type'));

        foreach ([[], ['type' => null], ['type' => ['a']], ['type' => 1.5], ['type' => ''], ['type' => str_repeat('a', 151)], ['type' => "a\nb"]] as $payload) {
            self::assertNull(InboxKeys::eventType($source, self::request(), $payload), json_encode($payload, JSON_THROW_ON_ERROR));
        }

        self::assertNull(InboxKeys::eventType($source, self::request(), null));
    }

    public function test_the_longest_event_type_that_fits_is_kept(): void
    {
        $source = self::source(new ValueLocation(ValueFrom::PayloadPath, 'type'));

        self::assertSame(str_repeat('a', 150), InboxKeys::eventType($source, self::request(), ['type' => str_repeat('a', 150)]));
    }
}
