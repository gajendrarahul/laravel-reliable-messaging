<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContext;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContextStack;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;
use PHPUnit\Framework\TestCase;

final class MessageContextStackTest extends TestCase
{
    public function test_it_starts_empty(): void
    {
        self::assertNull((new MessageContextStack)->current());
    }

    public function test_nested_contexts_are_restored_in_order(): void
    {
        $stack = new MessageContextStack;
        $outer = new MessageContext('outer');
        $inner = new MessageContext('inner', 'cause');

        $result = $stack->run($outer, function () use ($stack, $outer, $inner): string {
            $stack->run($inner, function () use ($stack, $inner): void {
                self::assertSame($inner, $stack->current());
            });
            self::assertSame($outer, $stack->current());

            return 'result';
        });

        self::assertSame('result', $result);
        self::assertNull($stack->current());
    }

    public function test_the_context_is_removed_when_the_callback_throws(): void
    {
        $stack = new MessageContextStack;

        try {
            $stack->run(new MessageContext('id'), static fn () => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
        }

        self::assertNull($stack->current());
    }

    public function test_an_id_too_long_for_its_column_is_rejected(): void
    {
        $this->expectException(InvalidOutboxableEvent::class);
        $this->expectExceptionMessage('"causationId"');

        new MessageContext('id', str_repeat('a', 101));
    }
}
