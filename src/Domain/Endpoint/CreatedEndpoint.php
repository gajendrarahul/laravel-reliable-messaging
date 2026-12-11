<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Endpoint;

use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;
use Gajendrarahul\ReliableMessaging\Domain\Shared\EndpointId;

/**
 * The result of creating an endpoint, and the only time its secret is available.
 * The secret is not part of dumps or JSON, and the object cannot be serialized.
 *
 * @property-read string $secret the plaintext "whsec_..." value to give the receiver
 */
final class CreatedEndpoint
{
    public readonly EndpointId $id;

    public function __construct(
        public readonly EndpointView $endpoint,
        private readonly SigningSecret $signingSecret,
    ) {
        $this->id = $endpoint->id;
    }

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
