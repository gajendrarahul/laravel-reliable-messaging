<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities;

/** A server that passed the checks. Refused servers throw instead. */
final readonly class DatabaseCapabilities
{
    /**
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $driver,
        public string $version,
        public bool $certified,
        public array $warnings = [],
    ) {}
}
