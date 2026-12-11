<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Database\Claiming;

use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\MessageClaimStrategy;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\UnsupportedDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\CapabilityDetector;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\DatabaseCapabilities;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/** Hands out a strategy only after the server has passed the capability check. */
final class DbClaimStrategyFactory implements ClaimStrategyFactory
{
    /** @var array<string, DatabaseCapabilities> servers that passed, per tenant and connection */
    private array $checked = [];

    /**
     * @param  list<SkipLockedClaimStrategy>  $strategies
     */
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly CapabilityDetector $detector,
        private readonly array $strategies,
    ) {}

    public function for(TenantContext $tenant): MessageClaimStrategy
    {
        $capabilities = $this->capabilities($tenant);

        foreach ($this->strategies as $strategy) {
            if ($strategy->supports($capabilities)) {
                return $strategy;
            }
        }

        throw UnsupportedDatabase::driver($capabilities->driver);
    }

    /**
     * Checked once per tenant. A refusal is not remembered, so a fixed server is picked up.
     *
     * @throws UnsupportedDatabase
     */
    public function capabilities(TenantContext $tenant): DatabaseCapabilities
    {
        $key = $tenant->tenantId."\0".$tenant->connectionName;

        if (! isset($this->checked[$key])) {
            $connection = $this->connections->connection($tenant->connectionName);

            if (! $connection instanceof Connection) {
                throw new \LogicException('LRM needs an Illuminate\\Database\\Connection.');
            }

            $this->checked[$key] = $this->detector->detect($connection);
        }

        return $this->checked[$key];
    }
}
