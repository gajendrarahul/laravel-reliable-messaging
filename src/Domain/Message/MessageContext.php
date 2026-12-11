<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Message;

use Gajendrarahul\ReliableMessaging\Domain\Shared\BoundedText;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;

/**
 * Where a message comes from: the correlation id groups everything triggered by
 * one originating request, the causation id names the immediate cause.
 */
final readonly class MessageContext
{
    public const MAX_ID_LENGTH = 100;

    /**
     * @throws InvalidOutboxableEvent
     */
    public function __construct(
        public string $correlationId,
        public ?string $causationId = null,
    ) {
        BoundedText::require('correlationId', $correlationId, self::MAX_ID_LENGTH);

        if ($causationId !== null) {
            BoundedText::require('causationId', $causationId, self::MAX_ID_LENGTH);
        }
    }
}
