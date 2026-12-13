<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidPayload;

/**
 * An inbound message as a processor sees it. The payload is what the sender signed,
 * byte for byte.
 */
final readonly class InboxMessage
{
    /**
     * @param  array<string, string>  $headers  only the ones the source stores, in lower case
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $source,
        public ?string $externalId,
        public string $idempotencyKey,
        public ?string $eventType,
        public string $payload,
        public array $headers,
        public \DateTimeImmutable $receivedAt,
        public string $correlationId,
    ) {}

    /**
     * The payload as an array.
     *
     * @return array<array-key, mixed>
     *
     * @throws InvalidPayload when it is not a JSON object or array; the verified body of a message
     *                        that was stored is JSON, so this only happens after outside tampering
     */
    public function json(): array
    {
        try {
            $decoded = json_decode($this->payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidPayload("The payload of inbox message {$this->id} is not valid JSON.");
        }

        if (! is_array($decoded)) {
            throw new InvalidPayload("The payload of inbox message {$this->id} is not a JSON object or array.");
        }

        return $decoded;
    }
}
