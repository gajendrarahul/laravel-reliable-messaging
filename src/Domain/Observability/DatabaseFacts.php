<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Observability;

/** What was found out about one database, before the checks judge it. */
final readonly class DatabaseFacts
{
    /**
     * @param  list<string>  $warnings
     * @param  list<string>  $missingTables
     * @param  list<string>  $missingIndexes
     */
    public function __construct(
        public string $driver,
        public string $version,
        /** Why LRM must not run here (version, binlog format), or null. */
        public ?string $capabilityProblem,
        public bool $certified,
        public array $warnings,
        public bool $readOnly,
        public array $missingTables,
        public array $missingIndexes,
        /** PHP time minus database time, in seconds, absolute. */
        public float $clockSkewSeconds,
    ) {}
}
