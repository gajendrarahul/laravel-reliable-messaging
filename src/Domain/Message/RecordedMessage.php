<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Message;

final readonly class RecordedMessage
{
    /**
     * @param  bool  $duplicate  true when an earlier message held the idempotency key; the other values describe that message
     */
    public function __construct(
        public string $messageId,
        public string $tenantId,
        public bool $duplicate,
        public int $deliveryCount,
        public MessageStatus $status,
    ) {}
}
