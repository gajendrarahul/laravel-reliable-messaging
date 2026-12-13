<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/** A verified request, ready to be stored. */
final readonly class NewInboxMessage
{
    /**
     * @param  array<string, string>  $headers  already allowlisted and redacted
     */
    public function __construct(
        public string $id,
        public string $source,
        public ?string $externalId,
        public string $idempotencyKey,
        public ?string $eventType,
        public string $payload,
        public string $payloadHash,
        public array $headers,
        public string $verificationMethod,
        public ?\DateTimeImmutable $signedAt,
        public int $maxAttempts,
        public string $correlationId,
    ) {}
}
