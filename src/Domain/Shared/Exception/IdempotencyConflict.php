<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

/** Two different facts claim the same idempotency key. */
final class IdempotencyConflict extends RecordingException
{
    public function __construct(public readonly string $existingMessageId)
    {
        parent::__construct(sprintf(
            'Message %s already uses this idempotency key with a different payload.',
            $existingMessageId,
        ));
    }
}
