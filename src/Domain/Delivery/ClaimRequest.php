<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

final readonly class ClaimRequest
{
    public const MAX_BATCH = 500;

    /**
     * @param  list<string>|null  $tenants  claim only these tenants; null means every tenant
     * @param  list<string>  $excludeTenants
     * @param  list<string>|null  $sources
     */
    public function __construct(
        public int $batchSize,
        public int $leaseSeconds,
        public string $workerId,
        public ?array $tenants = null,
        public array $excludeTenants = [],
        /** Inbox only: claim only these sources; null means every source. */
        public ?array $sources = null,
    ) {
        if ($batchSize < 1 || $batchSize > self::MAX_BATCH) {
            throw new \InvalidArgumentException('A batch size must be between 1 and '.self::MAX_BATCH.'.');
        }

        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('A lease must last at least one second.');
        }

        if ($workerId === '' || strlen($workerId) > 150) {
            throw new \InvalidArgumentException('A worker id must be 1 to 150 characters.');
        }

        // An empty list would silently mean "no filter" in SQL.
        if ($sources === []) {
            throw new \InvalidArgumentException('A source filter must name at least one source, or be null.');
        }

        if ($tenants === []) {
            throw new \InvalidArgumentException('A tenant filter must name at least one tenant, or be null.');
        }
    }
}
