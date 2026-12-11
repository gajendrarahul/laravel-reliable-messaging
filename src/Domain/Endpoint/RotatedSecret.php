<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Endpoint;

use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;

/**
 * The result of rotating a secret, and the only time the new one is available.
 *
 * @property-read string $secret the new plaintext "whsec_..." value
 */
final class RotatedSecret
{
    /**
     * @param  \DateTimeImmutable|null  $previousExpiresAt  until then, the old secret still signs too
     */
    public function __construct(
        private readonly SigningSecret $signingSecret,
        public readonly int $version,
        public readonly ?\DateTimeImmutable $previousExpiresAt,
    ) {}

    public function __get(string $name): string
    {
        return $name === 'secret'
            ? $this->signingSecret->reveal()
            : throw new \LogicException("Unknown property {$name}.");
    }

    public function __isset(string $name): bool
    {
        return $name === 'secret';
    }
}
