<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Observability;

/** The configuration choices that the health command reports on. */
final readonly class ConfigurationFacts
{
    public function __construct(
        public bool $insecureHttpAllowed,
        public bool $proxyConfigured,
        public int $allowedCidrs,
        public bool $circuitBreakerEnabled,
    ) {}
}
