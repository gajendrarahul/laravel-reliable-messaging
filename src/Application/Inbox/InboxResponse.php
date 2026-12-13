<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Inbox;

/**
 * What the inbox answers a sender (docs/api/inbox-api.md, "Responses"). The bodies
 * are fixed and generic: they say nothing about why a request was refused beyond
 * the table, so they cannot be used to find out which tenants or sources exist.
 */
final readonly class InboxResponse
{
    /**
     * @param  array<string, string>  $body
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public int $status,
        public array $body,
        public array $headers = [],
    ) {}

    public static function accepted(string $id): self
    {
        return new self(202, ['status' => 'accepted', 'inbox_message_id' => $id]);
    }

    public static function duplicate(string $id): self
    {
        return new self(202, ['status' => 'duplicate', 'inbox_message_id' => $id]);
    }

    public static function payloadTooLarge(): self
    {
        return new self(413, ['error' => 'payload_too_large']);
    }

    public static function unsupportedMediaType(): self
    {
        return new self(415, ['error' => 'unsupported_media_type']);
    }

    public static function invalidPayload(): self
    {
        return new self(400, ['error' => 'invalid_payload']);
    }

    public static function notFound(): self
    {
        return new self(404, ['error' => 'not_found']);
    }

    public static function unauthorized(): self
    {
        return new self(401, ['error' => 'unauthorized']);
    }

    public static function missingIdempotencyKey(): self
    {
        return new self(400, ['error' => 'missing_idempotency_key']);
    }

    public static function unavailable(): self
    {
        return new self(503, ['error' => 'temporarily_unavailable'], ['Retry-After' => '30']);
    }
}
