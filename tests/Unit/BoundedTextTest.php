<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Shared\BoundedText;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BoundedTextTest extends TestCase
{
    public function test_the_limit_counts_characters_not_bytes(): void
    {
        $text = str_repeat('é', 10);

        self::assertSame($text, BoundedText::require('field', $text, 10));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalid(): array
    {
        return [
            'empty' => [''],
            'too long' => [str_repeat('a', 11)],
            'NUL byte' => ["a\0b"],
            'invalid UTF-8' => ["\xB1\x31"],
        ];
    }

    #[DataProvider('invalid')]
    public function test_it_rejects_text_the_database_could_not_store(string $value): void
    {
        $this->expectException(InvalidOutboxableEvent::class);
        $this->expectExceptionMessage('"field"');

        BoundedText::require('field', $value, 10);
    }
}
