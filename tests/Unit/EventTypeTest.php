<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventTypeTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function valid(): array
    {
        return [
            'dotted' => ['order.placed'],
            'one word' => ['ping'],
            'all separators' => ['billing.invoice_paid-v2'],
            '150 characters' => [str_repeat('a', 150)],
        ];
    }

    #[DataProvider('valid')]
    public function test_it_accepts_a_valid_type(string $type): void
    {
        self::assertSame($type, (new EventType($type))->value);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalid(): array
    {
        return [
            'empty' => [''],
            'uppercase' => ['Order.Placed'],
            'leading dot' => ['.order'],
            'trailing dot' => ['order.'],
            'double separator' => ['order..placed'],
            'space' => ['order placed'],
            'wildcard' => ['order.*'],
            'trailing newline' => ["order\n"],
            '151 characters' => [str_repeat('a', 151)],
        ];
    }

    #[DataProvider('invalid')]
    public function test_it_rejects_an_invalid_type(string $type): void
    {
        $this->expectException(InvalidOutboxableEvent::class);
        $this->expectExceptionMessage('"eventType"');

        new EventType($type);
    }
}
