<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Delivery;

final readonly class ClaimRequest
{
    public const MAX_BATCH = 500;

    /**
     * @param  list<string>|null  $tenants  claim only these tenants; null means every tenant
     * @param  list<string>  $excludeTenants
     */
    public function __construct(
        public int $batchSize,
        public int $leaseSeconds,
        public string $workerId,
        public ?array $tenants = null,
        public array $excludeTenants = [],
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
        if ($tenants === []) {
            throw new \InvalidArgumentException('A tenant filter must name at least one tenant, or be null.');
        }
    }
}
