<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;

/**
 * Text that fits its column on both engines. PostgreSQL rejects NUL bytes and
 * invalid UTF-8 with an error that would abort the host's transaction, so they
 * are refused before any SQL runs.
 */
final class BoundedText
{
    /**
     * @throws InvalidOutboxableEvent
     */
    public static function require(string $field, string $value, int $maxLength): string
    {
        if ($value === '') {
            throw InvalidOutboxableEvent::field($field, 'must not be empty.');
        }

        if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw InvalidOutboxableEvent::field($field, 'must be valid UTF-8 without NUL bytes.');
        }

        if (mb_strlen($value, 'UTF-8') > $maxLength) {
            throw InvalidOutboxableEvent::field($field, "must be at most {$maxLength} characters.");
        }

        return $value;
    }
}
