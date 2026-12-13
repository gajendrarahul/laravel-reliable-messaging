<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Shared\EventType;

/**
 * Reads the idempotency key and the event type out of a verified request. Pure.
 *
 * The sender chose both, so neither is trusted for more than it is: a key names a
 * message, an event type picks a processor from a fixed list.
 */
final class InboxKeys
{
    /**
     * @param  array<array-key, mixed>|null  $payload  the decoded JSON body
     * @return string|null null when the request has none, or one that cannot be stored (empty, too long or with control characters)
     */
    public static function idempotencyKey(SourceDefinition $source, InboundRequest $request, ?array $payload): ?string
    {
        $key = match ($source->idempotency) {
            IdempotencyStrategy::Header => $request->headers[$source->idempotencyWhere] ?? null,
            IdempotencyStrategy::PayloadPath => self::scalarAt($payload, $source->idempotencyWhere),
            IdempotencyStrategy::BodyHash => hash('sha256', $request->body),
        };

        return self::storable($key, SourceDefinition::MAX_KEY_LENGTH);
    }

    /**
     * @param  array<array-key, mixed>|null  $payload
     * @return string|null null when the source has no event type, the message has none, or it is not a name LRM can route on
     */
    public static function eventType(SourceDefinition $source, InboundRequest $request, ?array $payload): ?string
    {
        $location = $source->eventType;

        if ($location === null) {
            return null;
        }

        $value = match ($location->from) {
            ValueFrom::Header => $request->headers[$location->where] ?? null,
            ValueFrom::PayloadPath => self::scalarAt($payload, $location->where),
        };

        return self::storable($value, EventType::MAX_LENGTH);
    }

    /**
     * Strings and whole numbers only: an array or a float is not an id or a name.
     *
     * @param  array<array-key, mixed>|null  $payload
     */
    private static function scalarAt(?array $payload, string $path): ?string
    {
        $value = $payload;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return null;
            }

            $value = $value[$segment];
        }

        return match (true) {
            is_string($value) => $value,
            is_int($value) => (string) $value,
            default => null,
        };
    }

    private static function storable(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        // Surrounding space is how a copy-and-paste mistake looks; the sender's own value is kept otherwise.
        $value = trim($value);

        if ($value === '' || strlen($value) > $maxLength || preg_match('/[\x00-\x1F\x7F]/', $value) === 1 || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        return $value;
    }
}
