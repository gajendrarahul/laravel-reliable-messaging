<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Observability;

use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\MessageClaimStrategy;
use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimBatch;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimTarget;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxClaimBatch;
use Gajendrarahul\ReliableMessaging\Domain\Observability\MetricCatalog;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Claiming\MySqlSkipLockedClaimStrategy;

/** Times every claim (T2) and counts the rows it returned. The claim itself is untouched. */
final class MeteredClaimStrategyFactory implements ClaimStrategyFactory
{
    public function __construct(
        private readonly ClaimStrategyFactory $inner,
        private readonly MetricsRecorder $metrics,
    ) {}

    public function for(TenantContext $tenant): MessageClaimStrategy
    {
        $strategy = $this->inner->for($tenant);

        return new class($strategy, $this->metrics, $strategy instanceof MySqlSkipLockedClaimStrategy ? 'mysql' : 'pgsql') implements MessageClaimStrategy
        {
            public function __construct(
                private readonly MessageClaimStrategy $strategy,
                private readonly MetricsRecorder $metrics,
                private readonly string $driver,
            ) {}

            public function claim(TenantContext $tenant, ClaimTarget $target, ClaimRequest $request): ClaimBatch
            {
                $started = hrtime(true);
                $batch = $this->strategy->claim($tenant, $target, $request);
                $this->record('outbound', $started, count($batch->deliveries));

                return $batch;
            }

            public function claimInbox(TenantContext $tenant, ClaimRequest $request): InboxClaimBatch
            {
                $started = hrtime(true);
                $batch = $this->strategy->claimInbox($tenant, $request);
                $this->record('inbound', $started, count($batch->messages));

                return $batch;
            }

            public function lockExpired(TenantContext $tenant, ClaimTarget $target, int $limit, ?array $tenants = null, array $excludeTenants = []): array
            {
                return $this->strategy->lockExpired($tenant, $target, $limit, $tenants, $excludeTenants);
            }

            public function lockExpiredInbox(TenantContext $tenant, int $limit, ?array $tenants = null, array $excludeTenants = []): array
            {
                return $this->strategy->lockExpiredInbox($tenant, $limit, $tenants, $excludeTenants);
            }

            private function record(string $direction, int $started, int $rows): void
            {
                $this->metrics->observe(MetricCatalog::CLAIM_DURATION, (hrtime(true) - $started) / 1_000_000_000, ['direction' => $direction, 'driver' => $this->driver]);
                $this->metrics->observe(MetricCatalog::CLAIM_BATCH_SIZE, (float) $rows, ['direction' => $direction]);
            }
        };
    }
}
