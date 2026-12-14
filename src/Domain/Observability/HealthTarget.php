<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Observability;

use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

/** One thing a check is asked about: a database, and the tenants to look at in it. */
final class HealthTarget
{
    private ?DatabaseFacts $facts = null;

    /**
     * @param  list<string>|null  $tenants  null means every tenant in the database
     * @param  \Closure(): DatabaseFacts  $loadFacts  asked at most once, however many checks need it
     */
    public function __construct(
        public readonly TenantContext $scope,
        public readonly ?array $tenants,
        private readonly \Closure $loadFacts,
    ) {}

    public function facts(): DatabaseFacts
    {
        return $this->facts ??= ($this->loadFacts)();
    }
}
