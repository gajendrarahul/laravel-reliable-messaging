<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Message;

use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\PayloadTooLarge;

/** Limits on a message payload. The size is measured on the encoded bytes. */
final readonly class PayloadPolicy
{
    public const MAX_DEPTH = 64;

    public function __construct(public int $maxBytes) {}

    /**
     * @throws PayloadTooLarge
     */
    public function assertWithinLimit(string $encoded): void
    {
        $bytes = strlen($encoded);

        if ($bytes > $this->maxBytes) {
            throw new PayloadTooLarge($bytes, $this->maxBytes);
        }
    }
}
