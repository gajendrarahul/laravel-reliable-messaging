<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Contracts;

use Gajendrarahul\ReliableMessaging\Domain\Message\MessageRecord;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;

/**
 * @internal
 */
interface MessageSerializer
{
    /**
     * Canonical JSON object. These exact bytes are stored, hashed and later sent.
     *
     * @param  array<array-key, mixed>  $payload
     * @param  string  $field  named in the exception, "payload" or "metadata"
     *
     * @throws InvalidOutboxableEvent
     */
    public function serializePayload(array $payload, string $field = 'payload'): string;

    /** The request body for a stored message. Identical bytes on every call. */
    public function envelope(MessageRecord $message): string;
}
