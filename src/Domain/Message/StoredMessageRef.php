<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Message;

use Gajendrarahul\ReliableMessaging\Domain\Shared\MessageId;

/** What the database holds after an insert: the new row, or the earlier one with the same idempotency key. */
final readonly class StoredMessageRef
{
    public function __construct(
        public MessageId $id,
        public string $payloadHash,
        public MessageStatus $status,
        public int $deliveryCount,
        public bool $duplicate,
    ) {}
}
