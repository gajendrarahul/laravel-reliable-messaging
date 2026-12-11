<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Application\Pipeline;

use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointView;
use Psr\Log\LoggerInterface;

/**
 * The timeouts actually used. Endpoints are validated against the lease when
 * saved, but the lease can be shortened afterwards, so the request timeout is
 * cut to fit (docs/reliability/lease-management.md, "Timing constraints").
 */
final class EffectiveTimeouts
{
    /** @var array<string, true> endpoints already warned about */
    private array $warned = [];

    public function __construct(
        private readonly int $defaultConnectSeconds,
        private readonly int $defaultTimeoutSeconds,
        private readonly int $leaseSeconds,
        private readonly int $leaseSafetyMargin,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return array{int, int} connect timeout and total timeout, in seconds
     *
     * @phpstan-impure it logs the first time it cuts an endpoint's timeout
     */
    public function for(EndpointView $endpoint): array
    {
        $connect = $endpoint->connectTimeoutSeconds ?? $this->defaultConnectSeconds;
        $timeout = $endpoint->timeoutSeconds ?? $this->defaultTimeoutSeconds;
        $allowed = max(1, $this->leaseSeconds - $this->leaseSafetyMargin - $connect);

        if ($timeout <= $allowed) {
            return [$connect, $timeout];
        }

        if (! isset($this->warned[$endpoint->id->value])) {
            $this->warned[$endpoint->id->value] = true;
            $this->logger->warning('messaging.endpoint.timeout_clamped', [
                'tenant_id' => $endpoint->tenantId,
                'endpoint_id' => $endpoint->id->value,
                'configured_seconds' => $timeout,
                'used_seconds' => $allowed,
            ]);
        }

        return [$connect, $allowed];
    }
}
