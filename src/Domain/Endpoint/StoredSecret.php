<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Endpoint;

/** An endpoint's signing secret as it is stored: still encrypted. */
final readonly class StoredSecret
{
    public function __construct(
        public string $ciphertext,
        public int $version,
    ) {}
}
