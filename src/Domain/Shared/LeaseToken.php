<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared;

/**
 * Proof of ownership of a claimed row. It is not Stringable and dumps only a
 * prefix, so that it is not logged in full by accident.
 */
final readonly class LeaseToken
{
    public string $value;

    public function __construct(string $value)
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) !== 1) {
            throw new \InvalidArgumentException('A lease token must be a UUID.');
        }

        $this->value = strtolower($value);
    }

    /** Enough to match log lines with a row. */
    public function short(): string
    {
        return substr($this->value, 0, 8);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['value' => $this->short().'…'];
    }
}
