<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy;

use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantActivation;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;

/**
 * The one place a tenant is activated. Deactivation is guaranteed, including
 * when activation, the identity check or the work throws.
 */
final class TenantScope implements TenantActivation
{
    /** @var list<string> connections left open, least recently used first */
    private array $open = [];

    /**
     * @param  (\Closure(string): void)|null  $purge  closes a tenant connection; null when connections are not per tenant
     * @param  int  $maxOpenConnections  0 closes the connection after every tenant
     */
    public function __construct(
        private readonly TenantDatabaseManager $manager,
        private readonly ConnectionIdentityCheck $identity,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure $purge = null,
        private readonly int $maxOpenConnections = 0,
    ) {}

    /**
     * @template T
     *
     * @param  callable(TenantContext): T  $work
     * @return T
     */
    public function run(TenantContext $tenant, callable $work): mixed
    {
        $failure = null;

        try {
            $this->manager->activate($tenant);

            $expected = $this->manager->expectedDatabaseName($tenant);
            if ($expected !== null) {
                $this->identity->verify($tenant, $expected);
            }

            return $work($tenant);
        } catch (\Throwable $e) {
            $failure = $e;

            throw $e;
        } finally {
            $this->leave($tenant, $failure);
        }
    }

    /** A deactivation error is logged, and thrown only if it would not hide an earlier one. */
    private function leave(TenantContext $tenant, ?\Throwable $failure): void
    {
        try {
            try {
                $this->manager->deactivate($tenant);
            } finally {
                $this->release($tenant->connectionName);
            }
        } catch (\Throwable $e) {
            $this->logger->error('messaging.tenant_deactivation_failed', [
                'tenant_id' => $tenant->tenantId,
                'exception' => $e::class,
            ]);

            if ($failure === null) {
                throw $e;
            }
        }
    }

    private function release(string $connection): void
    {
        if ($this->purge === null) {
            return;
        }

        $this->open = array_values(array_diff($this->open, [$connection]));
        $this->open[] = $connection;

        while (count($this->open) > $this->maxOpenConnections) {
            ($this->purge)((string) array_shift($this->open));
        }
    }
}
