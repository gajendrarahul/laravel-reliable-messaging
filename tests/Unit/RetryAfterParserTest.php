<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Unit;

use Gajendrarahul\ReliableMessaging\Domain\Transport\RetryAfterParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetryAfterParserTest extends TestCase
{
    /**
     * Read at Wednesday, 21 October 2026, 07:00:00 UTC.
     *
     * @return array<string, array{?string, ?int}>
     */
    public static function headers(): array
    {
        return [
            'seconds' => ['120', 120],
            'zero' => ['0', 0],
            'leading zeros' => ['007', 7],
            'spaces around' => ['  30 ', 30],
            'too large for the column' => ['99999999999999999999', RetryAfterParser::MAX_SECONDS],
            'an HTTP date' => ['Wed, 21 Oct 2026 07:28:00 GMT', 1680],
            'the old RFC 850 form' => ['Wednesday, 21-Oct-26 07:28:00 GMT', 1680],
            'the asctime form' => ['Wed Oct 21 07:28:00 2026', 1680],
            'asctime with a padded day' => ['Sun Nov  1 07:00:00 2026', 950400],
            'a wrong day name changes nothing' => ['Mon, 21 Oct 2026 07:28:00 GMT', 1680],
            'right now' => ['Wed, 21 Oct 2026 07:00:00 GMT', 0],
            'in the past' => ['Wed, 21 Oct 2026 06:59:59 GMT', null],
            'negative' => ['-5', null],
            'a fraction' => ['1.5', null],
            'an impossible date' => ['Tue, 31 Feb 2027 07:28:00 GMT', null],
            'another time zone' => ['Wed, 21 Oct 2026 07:28:00 CET', null],
            'words' => ['later', null],
            'relative words PHP would understand' => ['tomorrow', null],
            'empty' => ['', null],
            'absent' => [null, null],
        ];
    }

    #[DataProvider('headers')]
    public function test_it_reads_the_header(?string $header, ?int $seconds): void
    {
        $now = new \DateTimeImmutable('2026-10-21 07:00:00', new \DateTimeZone('UTC'));

        self::assertSame($seconds, (new RetryAfterParser)->parse($header, $now));
    }
}
