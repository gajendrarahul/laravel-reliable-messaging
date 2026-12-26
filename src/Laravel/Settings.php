<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel;

use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitSettings;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\UnhandledEventPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Observability\ObservabilitySettings;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;

/** The validated configuration. */
final readonly class Settings
{
    /**
     * @param  list<int>  $allowedPorts
     * @param  list<string>  $allowedCidrs
     * @param  list<string>  $extraBlockedCidrs
     * @param  array<int, FailureClass>  $retryStatusOverrides
     * @param  list<string>  $inboxRouteMiddleware
     * @param  array<string, SourceDefinition>  $inboxSources
     * @param  array<string, array<string, class-string>>  $inboxProcessors  source => [event type or "*" => processor class]
     * @param  class-string|null  $contextResolver
     * @param  class-string|null  $connectionResolver
     * @param  class-string|null  $databaseManager
     */
    public function __construct(
        public ?string $connection,
        public string $tablePrefix,
        public int $mysqlLockWaitTimeout,
        public int $pgsqlLockTimeout,
        public int $pgsqlStatementTimeout,
        public TenancyMode $tenancyMode,
        public ?string $contextResolver,
        public ?string $connectionResolver,
        public ?string $databaseManager,
        public bool $purgeOnDeactivate,
        public int $maxOpenTenantConnections,
        public int $failedTenantBackoffSeconds,
        public ?string $producer,
        public int $maxPayloadBytes,
        public int $maxMetadataBytes,
        public bool $includeTenantIdInEnvelope,
        public int $httpTimeoutSeconds,
        public int $httpConnectTimeoutSeconds,
        public int $leaseSeconds,
        public int $leaseSafetyMargin,
        public int $maxAttempts,
        public bool $allowInsecureHttp,
        public array $allowedPorts,
        public array $allowedCidrs,
        public array $extraBlockedCidrs,
        public int $secretRotationOverlapSeconds,
        public int $signatureToleranceSeconds,
        public int $batchSize,
        public int $pollMinSleepMs,
        public int $pollMaxSleepMs,
        public int $recoveryIntervalSeconds,
        public int $recoveryBatch,
        public int $endpointDisabledDeferSeconds,
        public int $maxDeferralSeconds,
        public int $idleDisconnectSeconds,
        public int $maxConsecutiveInternalErrors,
        public int $retryInitialDelaySeconds,
        public bool $redisEnabled,
        public string $redisConnection,
        public string $redisKeyPrefix,
        public int $httpMaxResponseBytes,
        public int $httpExcerptBytes,
        public string $httpUserAgent,
        public ?string $httpProxy,
        public ?string $httpCaBundle,
        public float $retryMultiplier,
        public int $retryMaxDelaySeconds,
        public bool $retryHonorRetryAfter,
        public int $retryAfterMaxSeconds,
        public array $retryStatusOverrides,
        public int $retentionDeliveredDays,
        public bool $inboxRouteEnabled,
        public string $inboxRoutePrefix,
        public array $inboxRouteMiddleware,
        public bool $inboxTenantParameter,
        public int $inboxMaxBodyBytes,
        public int $inboxLeaseSeconds,
        public int $inboxMaxAttempts,
        public UnhandledEventPolicy $unhandledEventPolicy,
        public int $inboxMysqlLockWaitTimeout,
        public array $inboxSources,
        public array $inboxProcessors,
        public int $retentionInboxProcessedDays,
        public CircuitSettings $circuit,
        public ObservabilitySettings $observability,
    ) {}
}
