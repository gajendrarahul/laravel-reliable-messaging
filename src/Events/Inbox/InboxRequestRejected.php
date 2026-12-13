<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Events\Inbox;

/** A request was turned away and nothing was stored. It carries no body and no headers. */
final readonly class InboxRequestRejected
{
    /**
     * @param  string  $reason  for example "payload_too_large", "unsupported_media_type", "invalid_payload",
     *                          "unknown_source", "unknown_tenant", "unauthorized", "missing_idempotency_key"
     */
    public function __construct(
        public ?string $tenantId,
        public \DateTimeImmutable $occurredAt,
        public ?string $source,
        public string $reason,
        public int $httpStatus,
    ) {}
}
