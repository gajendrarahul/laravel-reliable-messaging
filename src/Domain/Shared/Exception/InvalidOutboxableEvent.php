<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared\Exception;

final class InvalidOutboxableEvent extends RecordingException
{
    private function __construct(
        public readonly string $field,
        string $reason,
    ) {
        parent::__construct(sprintf('Invalid outbox message field "%s": %s', $field, $reason));
    }

    /** $reason must describe the rule, never repeat the rejected value. */
    public static function field(string $field, string $reason): self
    {
        return new self($field, $reason);
    }
}
