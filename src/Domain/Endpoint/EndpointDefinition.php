<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Endpoint;

use Gajendrarahul\ReliableMessaging\Domain\Security\SigningSecret;

/** Everything needed to create an endpoint. Validated by EndpointPolicy when saved. */
final readonly class EndpointDefinition
{
    /**
     * @param  string  $name  unique per tenant
     * @param  array<array-key, string>  $eventTypes  exact types, "prefix.*" or "*"
     * @param  int|null  $timeoutSeconds  null = http.timeout_seconds
     * @param  int|null  $connectTimeoutSeconds  null = http.connect_timeout_seconds
     * @param  int|null  $maxAttempts  null = retry.max_attempts
     * @param  SigningSecret|null  $secret  null = generate one
     */
    public function __construct(
        public string $name,
        public string $url,
        public array $eventTypes,
        public ?int $timeoutSeconds = null,
        public ?int $connectTimeoutSeconds = null,
        public ?int $maxAttempts = null,
        public bool $allowInsecureHttp = false,
        public bool $enabled = true,
        public ?SigningSecret $secret = null,
    ) {}
}
