<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

final class PayloadTooLarge extends RecordingException
{
    public function __construct(
        public readonly int $bytes,
        public readonly int $maxBytes,
    ) {
        parent::__construct(sprintf(
            'The serialized payload is %d bytes; outbox.max_payload_bytes allows %d.',
            $bytes,
            $maxBytes,
        ));
    }
}
