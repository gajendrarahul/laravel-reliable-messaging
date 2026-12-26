<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel;

use Gajendrarahul\ReliableMessaging\Contracts\InboundSignatureVerifier;
use Gajendrarahul\ReliableMessaging\Contracts\InboxProcessor;
use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Domain\Circuit\CircuitSettings;
use Gajendrarahul\ReliableMessaging\Domain\Delivery\ClaimRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\IdempotencyStrategy;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\UnhandledEventPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Observability\ObservabilitySettings;
use Gajendrarahul\ReliableMessaging\Domain\Security\IpRangePolicy;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Shared\FailureClass;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Domain\Transport\ResponseClassifier;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\StandardWebhooksVerifier;

/**
 * Validates the database, tenancy, recording, endpoint and worker settings. Later phases add theirs.
 *
 * Laravel merges published config only at the top level, so a deleted nested
 * key is reported by name and never silently defaulted.
 */
final class ConfigValidator
{
    /** What MySQL's MEDIUMTEXT payload column can hold. */
    private const MAX_PAYLOAD_BYTES = 16777215;

    /** One year: longer than any retry should wait. */
    private const MAX_DELAY_SECONDS = 31_536_000;

    /** The excerpt is kept for every attempt, so it stays small. */
    private const MAX_EXCERPT_BYTES = 16384;

    /**
     * @param  array<array-key, mixed>  $config  the "reliable-messaging" array
     *
     * @throws InvalidConfiguration
     */
    public function validate(array $config): Settings
    {
        $connection = $this->value($config, 'database.connection');
        if ($connection !== null && (! is_string($connection) || $connection === '')) {
            throw InvalidConfiguration::forKey('database.connection', 'use a connection name or null.');
        }

        $prefix = $this->value($config, 'database.table_prefix');
        if (! is_string($prefix)) {
            throw InvalidConfiguration::forKey('database.table_prefix', 'must be a string.');
        }
        new TableNames($prefix);

        $modeValue = $this->value($config, 'tenancy.mode');
        $mode = is_string($modeValue) ? TenancyMode::tryFrom($modeValue) : null;
        if ($mode === null) {
            throw InvalidConfiguration::forKey('tenancy.mode', 'use "single", "shared" or "separate".');
        }

        $context = $this->implementation($config, 'tenancy.resolvers.context', TenantContextResolver::class);
        $resolver = $this->implementation($config, 'tenancy.resolvers.connection', TenantConnectionResolver::class);
        $manager = $this->implementation($config, 'tenancy.resolvers.manager', TenantDatabaseManager::class);

        $required = match ($mode) {
            TenancyMode::Single => [],
            TenancyMode::Shared => ['context' => $context],
            TenancyMode::Separate => ['context' => $context, 'connection' => $resolver, 'manager' => $manager],
        };

        foreach ($required as $name => $class) {
            if ($class === null) {
                throw InvalidConfiguration::forKey("tenancy.resolvers.{$name}", "required when tenancy.mode is \"{$mode->value}\".");
            }
        }

        if ($this->boolean($config, 'tenancy.business_connection_per_tenant') && $mode === TenancyMode::Shared) {
            throw InvalidConfiguration::forKey(
                'tenancy.mode',
                '"shared" cannot be atomic when business data lives in per-tenant databases. Use "separate".',
            );
        }

        $producer = $this->value($config, 'producer');
        if ($producer !== null && (! is_string($producer) || $producer === '' || mb_strlen($producer) > 100)) {
            throw InvalidConfiguration::forKey('producer', 'use a name of 1 to 100 characters, or null.');
        }

        $maxPayloadBytes = $this->integer($config, 'outbox.max_payload_bytes', 1);
        if ($maxPayloadBytes > self::MAX_PAYLOAD_BYTES) {
            throw InvalidConfiguration::forKey('outbox.max_payload_bytes', 'must be at most '.self::MAX_PAYLOAD_BYTES.'.');
        }

        $timeout = $this->integer($config, 'http.timeout_seconds', 1);
        $connectTimeout = $this->integer($config, 'http.connect_timeout_seconds', 1);
        $leaseSeconds = $this->integer($config, 'delivery.lease_seconds', 1);
        $margin = $this->integer($config, 'delivery.lease_safety_margin', 0);

        if ($leaseSeconds < $timeout + $connectTimeout + $margin) {
            throw InvalidConfiguration::forKey(
                'delivery.lease_seconds',
                'must be at least http.connect_timeout_seconds + http.timeout_seconds + delivery.lease_safety_margin.',
            );
        }

        $maxAttempts = $this->integer($config, 'retry.max_attempts', 1);
        if ($maxAttempts > 50) {
            throw InvalidConfiguration::forKey('retry.max_attempts', 'must be at most 50.');
        }

        $initialDelay = $this->delay($config, 'retry.initial_delay_seconds', 1);
        $maxDelay = $this->delay($config, 'retry.max_delay_seconds', 1);
        if ($maxDelay < $initialDelay) {
            throw InvalidConfiguration::forKey('retry.max_delay_seconds', 'must not be smaller than retry.initial_delay_seconds.');
        }

        $batchSize = $this->integer($config, 'delivery.batch_size', 1);
        if ($batchSize > ClaimRequest::MAX_BATCH) {
            throw InvalidConfiguration::forKey('delivery.batch_size', 'must be at most '.ClaimRequest::MAX_BATCH.'.');
        }

        $minSleep = $this->integer($config, 'delivery.poll_min_sleep_ms', 1);
        $maxSleep = $this->integer($config, 'delivery.poll_max_sleep_ms', 1);
        if ($maxSleep < $minSleep) {
            throw InvalidConfiguration::forKey('delivery.poll_max_sleep_ms', 'must not be smaller than delivery.poll_min_sleep_ms.');
        }

        $circuit = $this->circuit($config, $leaseSeconds);
        $observability = $this->observability($config);

        $disabledDefer = $this->integer($config, 'delivery.endpoint_disabled_defer_seconds', 1);
        $maxDeferral = $this->delay($config, 'delivery.max_deferral_seconds', 1);
        // A shorter limit would give up the second time a delivery is looked at.
        if ($maxDeferral <= max($disabledDefer, $circuit->maxOpenSeconds)) {
            throw InvalidConfiguration::forKey(
                'delivery.max_deferral_seconds',
                'must be more than delivery.endpoint_disabled_defer_seconds and circuit_breaker.max_open_seconds.',
            );
        }

        $allowedCidrs = $this->cidrs($config, 'security.allowed_cidrs');
        $extraBlockedCidrs = $this->cidrs($config, 'security.extra_blocked_cidrs');

        // Malformed ranges, and an allowed range that covers a cloud metadata address, stop the boot.
        new IpRangePolicy($allowedCidrs, $extraBlockedCidrs);

        $inboxMaxAttempts = $this->integer($config, 'inbox.max_attempts', 1);
        if ($inboxMaxAttempts > 50) {
            throw InvalidConfiguration::forKey('inbox.max_attempts', 'must be at most 50.');
        }

        $inboxMaxBody = $this->integer($config, 'inbox.max_body_bytes', 1);
        if ($inboxMaxBody > self::MAX_PAYLOAD_BYTES) {
            throw InvalidConfiguration::forKey('inbox.max_body_bytes', 'must be at most '.self::MAX_PAYLOAD_BYTES.'.');
        }

        $policyValue = $this->value($config, 'inbox.unhandled_event_policy');
        $policy = is_string($policyValue) ? UnhandledEventPolicy::tryFrom($policyValue) : null;
        if ($policy === null) {
            throw InvalidConfiguration::forKey('inbox.unhandled_event_policy', 'use "dead_letter" or "skip".');
        }

        $sources = $this->inboxSources($config, $inboxMaxAttempts);

        return new Settings(
            connection: $connection,
            tablePrefix: $prefix,
            mysqlLockWaitTimeout: $this->integer($config, 'database.mysql.lock_wait_timeout', 1),
            pgsqlLockTimeout: $this->integer($config, 'database.pgsql.lock_timeout', 1),
            pgsqlStatementTimeout: $this->integer($config, 'database.pgsql.statement_timeout', 1),
            tenancyMode: $mode,
            contextResolver: $context,
            connectionResolver: $resolver,
            databaseManager: $manager,
            purgeOnDeactivate: $this->boolean($config, 'tenancy.purge_on_deactivate'),
            maxOpenTenantConnections: $this->integer($config, 'tenancy.max_open_tenant_connections', 1),
            failedTenantBackoffSeconds: $this->integer($config, 'tenancy.failed_tenant_backoff_seconds', 0),
            producer: $producer,
            maxPayloadBytes: $maxPayloadBytes,
            maxMetadataBytes: $this->integer($config, 'outbox.max_metadata_bytes', 1),
            includeTenantIdInEnvelope: $this->boolean($config, 'security.include_tenant_id_in_envelope'),
            httpTimeoutSeconds: $timeout,
            httpConnectTimeoutSeconds: $connectTimeout,
            leaseSeconds: $leaseSeconds,
            leaseSafetyMargin: $margin,
            maxAttempts: $maxAttempts,
            allowInsecureHttp: $this->boolean($config, 'security.allow_insecure_http'),
            allowedPorts: $this->ports($config, 'security.allowed_ports'),
            allowedCidrs: $allowedCidrs,
            extraBlockedCidrs: $extraBlockedCidrs,
            secretRotationOverlapSeconds: $this->integer($config, 'security.secret_rotation_overlap_seconds', 0),
            signatureToleranceSeconds: $this->integer($config, 'security.signature_tolerance_seconds', 1),
            batchSize: $batchSize,
            pollMinSleepMs: $minSleep,
            pollMaxSleepMs: $maxSleep,
            recoveryIntervalSeconds: $this->integer($config, 'delivery.recovery_interval_seconds', 0),
            recoveryBatch: $this->integer($config, 'delivery.recovery_batch', 1),
            endpointDisabledDeferSeconds: $disabledDefer,
            maxDeferralSeconds: $maxDeferral,
            idleDisconnectSeconds: $this->integer($config, 'delivery.idle_disconnect_seconds', 1),
            maxConsecutiveInternalErrors: $this->integer($config, 'delivery.max_consecutive_internal_errors', 1),
            retryInitialDelaySeconds: $initialDelay,
            retryMultiplier: $this->multiplier($config, 'retry.multiplier'),
            retryMaxDelaySeconds: $maxDelay,
            retryHonorRetryAfter: $this->boolean($config, 'retry.honor_retry_after'),
            retryAfterMaxSeconds: $this->delay($config, 'retry.retry_after_max_seconds', 0),
            retryStatusOverrides: $this->statusOverrides($config, 'retry.status_overrides'),
            retentionDeliveredDays: $this->integer($config, 'retention.delivered_days', 0),
            inboxRouteEnabled: $this->boolean($config, 'inbox.route.enabled'),
            inboxRoutePrefix: $this->routePrefix($config, 'inbox.route.prefix'),
            inboxRouteMiddleware: $this->middleware($config, 'inbox.route.middleware'),
            inboxTenantParameter: $this->boolean($config, 'inbox.route.tenant_parameter'),
            inboxMaxBodyBytes: $inboxMaxBody,
            inboxLeaseSeconds: $this->integer($config, 'inbox.lease_seconds', 1),
            inboxMaxAttempts: $inboxMaxAttempts,
            unhandledEventPolicy: $policy,
            inboxMysqlLockWaitTimeout: $this->inboxLockWait($config),
            inboxSources: $sources,
            inboxProcessors: $this->processors($config, array_keys($sources)),
            retentionInboxProcessedDays: $this->integer($config, 'retention.inbox_processed_days', 0),
            circuit: $circuit,
            observability: $observability,
            redisEnabled: $this->boolean($config, 'redis.enabled'),
            redisConnection: $this->text($config, 'redis.connection'),
            redisKeyPrefix: $this->text($config, 'redis.key_prefix'),
            httpMaxResponseBytes: $this->integer($config, 'http.max_response_bytes', 1),
            httpExcerptBytes: $this->excerptBytes($config, 'http.response_excerpt_bytes'),
            httpUserAgent: $this->userAgent($config, 'http.user_agent'),
            httpProxy: $this->optionalText($config, 'http.proxy'),
            httpCaBundle: $this->caBundle($config, 'http.ca_bundle'),
        );
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @return array<string, SourceDefinition>
     */
    private function inboxSources(array $config, int $defaultMaxAttempts): array
    {
        $value = $this->value($config, 'inbox.sources');

        if (! is_array($value)) {
            throw InvalidConfiguration::forKey('inbox.sources', 'must be an array of sources.');
        }

        $sources = [];

        foreach ($value as $name => $entry) {
            $name = (string) $name;
            $source = SourceDefinition::fromConfig($name, $entry, $defaultMaxAttempts);

            if ($source->verifier !== SourceDefinition::STANDARD_WEBHOOKS
                && (! class_exists($source->verifier) || ! is_subclass_of($source->verifier, InboundSignatureVerifier::class))) {
                throw InvalidConfiguration::forKey(
                    "inbox.sources.{$name}.verifier",
                    'use "'.SourceDefinition::STANDARD_WEBHOOKS.'" or the name of a class implementing '.InboundSignatureVerifier::class.'. There is no way to turn verification off.',
                );
            }

            // The signature covers webhook-id, the timestamp and the body, and no other header. A key from any other
            // header could be changed on a captured request, which would then be processed once per key.
            if (in_array($source->verifier, [SourceDefinition::STANDARD_WEBHOOKS, StandardWebhooksVerifier::class], true)
                && $source->idempotency === IdempotencyStrategy::Header
                && $source->idempotencyWhere !== 'webhook-id') {
                throw InvalidConfiguration::forKey(
                    "inbox.sources.{$name}.idempotency.header",
                    'must be "webhook-id" with the Standard Webhooks verifier: other headers are not covered by the signature. For a key in the body use the "payload_path" strategy.',
                );
            }

            $secrets = is_array($entry) ? ($entry['secrets'] ?? []) : [];

            if (! is_array($secrets) || array_filter($secrets, static fn (mixed $secret): bool => ! is_string($secret) || $secret === '') !== []) {
                throw InvalidConfiguration::forKey("inbox.sources.{$name}.secrets", 'must be a list of non-empty strings.');
            }

            $sources[$name] = $source;
        }

        return $sources;
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @param  list<string>  $sources
     * @return array<string, array<string, class-string>>
     */
    private function processors(array $config, array $sources): array
    {
        $value = $this->value($config, 'inbox.processors');

        if (! is_array($value)) {
            throw InvalidConfiguration::forKey('inbox.processors', 'must be an array: [source => [event type or "*" => processor class]].');
        }

        $processors = [];

        foreach ($value as $source => $routes) {
            $source = (string) $source;

            if (! in_array($source, $sources, true)) {
                throw InvalidConfiguration::forKey("inbox.processors.{$source}", 'names a source that is not in inbox.sources.');
            }

            if (! is_array($routes)) {
                throw InvalidConfiguration::forKey("inbox.processors.{$source}", 'must be an array of [event type or "*" => processor class].');
            }

            foreach ($routes as $eventType => $class) {
                $eventType = (string) $eventType;

                if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, InboxProcessor::class)) {
                    throw InvalidConfiguration::forKey("inbox.processors.{$source}.{$eventType}", 'must be the name of a class implementing '.InboxProcessor::class.'.');
                }

                $processors[$source][$eventType] = $class;
            }
        }

        return $processors;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function inboxLockWait(array $config): int
    {
        $value = $this->value($config, 'inbox.mysql_lock_wait_timeout');

        if ($value === null) {
            return $this->integer($config, 'database.mysql.lock_wait_timeout', 1);
        }

        if (! is_int($value) || $value < 1) {
            throw InvalidConfiguration::forKey('inbox.mysql_lock_wait_timeout', 'must be an integer of at least 1, or null to use database.mysql.lock_wait_timeout.');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function routePrefix(array $config, string $key): string
    {
        $value = $this->value($config, $key);

        // Several path segments are fine; what matters is that nothing in it is a route parameter or a trick.
        if (! is_string($value) || preg_match('~\A[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*\z~', $value) !== 1) {
            throw InvalidConfiguration::forKey($key, 'must be a path such as "webhooks", without slashes at either end.');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @return list<string>
     */
    private function middleware(array $config, string $key): array
    {
        $value = $this->value($config, $key);

        if (! is_array($value) || ! array_is_list($value) || array_filter($value, static fn (mixed $entry): bool => ! is_string($entry) || $entry === '') !== []) {
            throw InvalidConfiguration::forKey($key, 'must be a list of middleware names.');
        }

        /** @var list<string> $value */
        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function observability(array $config): ObservabilitySettings
    {
        $channel = $this->value($config, 'observability.log_channel');

        if ($channel !== null && (! is_string($channel) || $channel === '')) {
            throw InvalidConfiguration::forKey('observability.log_channel', 'must be a log channel name, or null for the default.');
        }

        $level = $this->value($config, 'observability.log_level');

        if ($level !== 'debug' && $level !== 'info') {
            throw InvalidConfiguration::forKey('observability.log_level', 'must be "debug" or "info".');
        }

        $eventType = $this->value($config, 'observability.metric_labels.event_type');

        if (! is_bool($eventType)) {
            throw InvalidConfiguration::forKey('observability.metric_labels.event_type', 'must be true or false.');
        }

        return new ObservabilitySettings(
            $channel,
            $level === 'info',
            $this->implementation($config, 'observability.metrics_recorder', MetricsRecorder::class),
            $this->integer($config, 'observability.backlog_collect_interval_seconds', 1),
            $eventType,
            $this->boolean($config, 'observability.events.delivery_succeeded'),
            $this->boolean($config, 'observability.trust_incoming_correlation'),
        );
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function circuit(array $config, int $leaseSeconds): CircuitSettings
    {
        $threshold = $this->integer($config, 'circuit_breaker.failure_threshold', 1);
        $open = $this->delay($config, 'circuit_breaker.open_seconds', 1);
        $maxOpen = $this->delay($config, 'circuit_breaker.max_open_seconds', 1);

        if ($maxOpen < $open) {
            throw InvalidConfiguration::forKey('circuit_breaker.max_open_seconds', 'must not be smaller than circuit_breaker.open_seconds.');
        }

        // null means the probe may take as long as any delivery.
        $probeLease = $this->value($config, 'circuit_breaker.probe_lease_seconds') === null
            ? $leaseSeconds
            : $this->integer($config, 'circuit_breaker.probe_lease_seconds', 1);

        return new CircuitSettings(
            $this->boolean($config, 'circuit_breaker.enabled'),
            $threshold,
            $open,
            $maxOpen,
            $probeLease,
        );
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function delay(array $config, string $key, int $minimum): int
    {
        $seconds = $this->integer($config, $key, $minimum);

        if ($seconds > self::MAX_DELAY_SECONDS) {
            throw InvalidConfiguration::forKey($key, 'must be at most '.self::MAX_DELAY_SECONDS.'.');
        }

        return $seconds;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function multiplier(array $config, string $key): float
    {
        $value = $this->value($config, $key);

        if (! (is_int($value) || is_float($value)) || ! ($value >= 1 && $value <= 100)) {
            throw InvalidConfiguration::forKey($key, 'must be a number from 1 to 100.');
        }

        return (float) $value;
    }

    /**
     * Operators may change what a status means, but may not turn something that
     * needs a person (a refused credential, a redirect) into endless retrying.
     *
     * @param  array<array-key, mixed>  $config
     * @return array<int, FailureClass>
     */
    private function statusOverrides(array $config, string $key): array
    {
        $value = $this->value($config, $key);

        if (! is_array($value)) {
            throw InvalidConfiguration::forKey($key, "must be an array such as ['409' => 'transient'].");
        }

        $overrides = [];

        foreach ($value as $status => $name) {
            if (! is_int($status) || $status < 100 || $status > 599 || ($status >= 200 && $status < 300)) {
                throw InvalidConfiguration::forKey($key, "\"{$status}\" is not an HTTP status that can fail.");
            }

            $class = is_string($name) ? FailureClass::tryFrom($name) : null;

            if ($class === null) {
                throw InvalidConfiguration::forKey($key, "status {$status} must be \"transient\", \"permanent\", \"security\" or \"configuration\".");
            }

            $default = ResponseClassifier::defaultClassFor($status);

            if ($class === FailureClass::Transient && in_array($default, [FailureClass::Security, FailureClass::Configuration], true)) {
                throw InvalidConfiguration::forKey($key, "status {$status} is a {$default->value} failure and cannot be made transient.");
            }

            $overrides[$status] = $class;
        }

        return $overrides;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function excerptBytes(array $config, string $key): int
    {
        $bytes = $this->integer($config, $key, 0);

        if ($bytes > self::MAX_EXCERPT_BYTES) {
            throw InvalidConfiguration::forKey($key, 'must be at most '.self::MAX_EXCERPT_BYTES.'.');
        }

        return $bytes;
    }

    /**
     * It is sent as a header, so it must not be able to start another one.
     *
     * @param  array<array-key, mixed>  $config
     */
    private function userAgent(array $config, string $key): string
    {
        $value = $this->text($config, $key);

        if (strlen($value) > 255 || preg_match('/\A[\x20-\x7e]+\z/', $value) !== 1) {
            throw InvalidConfiguration::forKey($key, 'use at most 255 printable ASCII characters.');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function optionalText(array $config, string $key): ?string
    {
        return $this->value($config, $key) === null ? null : $this->text($config, $key);
    }

    /**
     * There is deliberately no way to turn certificate checking off, so false is
     * not a value this accepts.
     *
     * @param  array<array-key, mixed>  $config
     */
    private function caBundle(array $config, string $key): ?string
    {
        $path = $this->optionalText($config, $key);

        if ($path !== null && ! (is_file($path) && is_readable($path))) {
            throw InvalidConfiguration::forKey($key, 'must be the path of a readable certificate file, or null.');
        }

        return $path;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function value(array $config, string $key): mixed
    {
        $value = $config;

        foreach (explode('.', $key) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                throw InvalidConfiguration::forKey($key, 'the key is missing. Compare your file with the package default.');
            }

            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function integer(array $config, string $key, int $minimum): int
    {
        $value = $this->value($config, $key);

        if (! is_int($value) || $value < $minimum) {
            throw InvalidConfiguration::forKey($key, "must be an integer of at least {$minimum}.");
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function text(array $config, string $key): string
    {
        $value = $this->value($config, $key);

        if (! is_string($value) || $value === '') {
            throw InvalidConfiguration::forKey($key, 'must be a non-empty string.');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @return list<string>
     */
    private function cidrs(array $config, string $key): array
    {
        $value = $this->value($config, $key);

        if (! is_array($value) || ! array_is_list($value) || array_filter($value, static fn (mixed $entry): bool => ! is_string($entry)) !== []) {
            throw InvalidConfiguration::forKey($key, 'must be a list of IP addresses or ranges such as "10.0.0.0/8".');
        }

        /** @var list<string> $value */
        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @return list<int>
     */
    private function ports(array $config, string $key): array
    {
        $value = $this->value($config, $key);
        $ports = is_array($value)
            ? array_values(array_filter($value, static fn (mixed $port): bool => is_int($port) && $port >= 1 && $port <= 65535))
            : [];

        if (! is_array($value) || $ports === [] || count($ports) !== count($value)) {
            throw InvalidConfiguration::forKey($key, 'must be a list of port numbers.');
        }

        return $ports;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function boolean(array $config, string $key): bool
    {
        $value = $this->value($config, $key);

        if (! is_bool($value)) {
            throw InvalidConfiguration::forKey($key, 'must be true or false.');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @param  class-string  $contract
     * @return class-string|null
     */
    private function implementation(array $config, string $key, string $contract): ?string
    {
        $value = $this->value($config, $key);

        if ($value === null) {
            return null;
        }

        if (! is_string($value) || ! class_exists($value) || ! is_subclass_of($value, $contract)) {
            throw InvalidConfiguration::forKey($key, "must be the name of a class implementing {$contract}, or null.");
        }

        return $value;
    }
}
