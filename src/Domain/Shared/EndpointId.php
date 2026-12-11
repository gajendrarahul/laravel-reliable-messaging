<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Shared;

final readonly class EndpointId implements \Stringable
{
    public string $value;

    public function __construct(string $value)
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) !== 1) {
            throw new \InvalidArgumentException('An endpoint id must be a UUID.');
        }

        $this->value = strtolower($value);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
