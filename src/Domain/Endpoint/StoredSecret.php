<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Endpoint;

/** An endpoint's signing secrets as they are stored: still encrypted. */
final readonly class StoredSecret
{
    /**
     * @param  ?string  $previousCiphertext  the secret before the last rotation, only while its overlap lasts
     */
    public function __construct(
        public string $ciphertext,
        public int $version,
        public ?string $previousCiphertext = null,
    ) {}
}
