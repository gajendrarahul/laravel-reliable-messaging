<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities;

/** Raw facts about a database server, before they are judged. */
final readonly class ServerInfo
{
    /**
     * @param  list<string>  $missingClaimIndexes
     */
    public function __construct(
        public string $driver,
        public string $version,
        public bool $readOnly = false,
        public bool $binaryLogEnabled = false,
        public ?string $binlogFormat = null,
        public ?int $lockWaitTimeout = null,
        public ?string $defaultIsolation = null,
        public array $missingClaimIndexes = [],
    ) {}
}
