<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Transport;

/**
 * Reads a Retry-After header: seconds ("120") or an HTTP date. Anything else,
 * including a time in the past, is ignored. Pure.
 */
final class RetryAfterParser
{
    /** The largest value the database column holds. */
    public const MAX_SECONDS = 2_147_483_647;

    /** The three date forms of RFC 9110, after the day name has been removed. */
    private const FORMATS = [
        'd M Y H:i:s \G\M\T',  // Sun, 06 Nov 1994 08:49:37 GMT
        'd-M-y H:i:s \G\M\T',  // Sunday, 06-Nov-94 08:49:37 GMT
        'M j H:i:s Y',         // Sun Nov  6 08:49:37 1994
    ];

    /**
     * @return int|null seconds to wait from $now
     */
    public function parse(?string $header, \DateTimeImmutable $now): ?int
    {
        $header = trim($header ?? '');

        if ($header === '' || strlen($header) > 64) {
            return null;
        }

        if (ctype_digit($header)) {
            $digits = ltrim($header, '0');

            return strlen($digits) > 10 ? self::MAX_SECONDS : min((int) $digits, self::MAX_SECONDS);
        }

        // The day name is dropped: PHP would otherwise move the date to match a wrong one.
        $date = preg_replace(['/\A[A-Za-z]{3,9},?\s+/', '/\s+/'], ['', ' '], $header);

        foreach (self::FORMATS as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!'.$format, (string) $date, new \DateTimeZone('UTC'));
            $problems = \DateTimeImmutable::getLastErrors();

            // A warning means an impossible date, such as 31 February.
            if ($parsed === false || ($problems !== false && $problems['warning_count'] > 0)) {
                continue;
            }

            $seconds = $parsed->getTimestamp() - $now->getTimestamp();

            return $seconds < 0 ? null : min($seconds, self::MAX_SECONDS);
        }

        return null;
    }
}
