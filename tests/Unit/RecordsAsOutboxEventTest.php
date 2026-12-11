<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Contracts\OutboxableEvent;
use Gajendrarahul\ReliableMessaging\Support\RecordsAsOutboxEvent;
use PHPUnit\Framework\TestCase;

final class RecordsAsOutboxEventTest extends TestCase
{
    public function test_it_supplies_the_optional_parts_of_an_event(): void
    {
        $event = new class implements OutboxableEvent
        {
            use RecordsAsOutboxEvent;

            public function eventType(): string
            {
                return 'order.placed';
            }

            public function aggregateType(): string
            {
                return 'order';
            }

            public function aggregateId(): string
            {
                return '1';
            }

            public function payload(): array
            {
                return [];
            }
        };

        self::assertSame(1, $event->schemaVersion());
        self::assertNull($event->idempotencyKey());
        self::assertNull($event->occurredAt());
    }
}
