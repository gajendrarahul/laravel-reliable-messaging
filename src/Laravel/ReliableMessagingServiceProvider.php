<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Laravel;

use Gajendrarahul\ReliableMessaging\Application\DeadLetters\DeadLetterManager;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\LeaseRecovery;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\OutboxWorker;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryCounts;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRequest;
use Gajendrarahul\ReliableMessaging\Application\Dispatch\RecoveryRunner;
use Gajendrarahul\ReliableMessaging\Application\Endpoints\EndpointManager;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxDeadLetterManager;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxIngestor;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxLeaseRecovery;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxProcessorRunner;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxPruner;
use Gajendrarahul\ReliableMessaging\Application\Inbox\InboxWorker;
use Gajendrarahul\ReliableMessaging\Application\Inbox\ProcessorOutcomeClassifier;
use Gajendrarahul\ReliableMessaging\Application\Inbox\ProcessorRegistry;
use Gajendrarahul\ReliableMessaging\Application\Observability\BacklogCollector;
use Gajendrarahul\ReliableMessaging\Application\Observability\EventMetrics;
use Gajendrarahul\ReliableMessaging\Application\Observability\HealthChecker;
use Gajendrarahul\ReliableMessaging\Application\Observability\MeteredEventPublisher;
use Gajendrarahul\ReliableMessaging\Application\Operations\DatabaseScopes;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\AttemptCompletion;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Deferral;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\DeliveryPipeline;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\EffectiveTimeouts;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\BeginAttempt;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\BuildRequest;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\CircuitGate;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\Classify;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\Complete;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\EndpointGate;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\LoadDeliveryContext;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\ResolveDestination;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\Send;
use Gajendrarahul\ReliableMessaging\Application\Pipeline\Stages\Sign;
use Gajendrarahul\ReliableMessaging\Application\Recording\DbDeliveryPlanner;
use Gajendrarahul\ReliableMessaging\Application\Recording\DbOutboxRecorder;
use Gajendrarahul\ReliableMessaging\Application\Recording\RecordingConnection;
use Gajendrarahul\ReliableMessaging\Application\Retention\Pruner;
use Gajendrarahul\ReliableMessaging\Application\Retry\BoundedRetryPolicy;
use Gajendrarahul\ReliableMessaging\Application\Retry\ExponentialJitterRetryPolicy;
use Gajendrarahul\ReliableMessaging\Application\Status\StatusReporter;
use Gajendrarahul\ReliableMessaging\Contracts\AttemptRepository;
use Gajendrarahul\ReliableMessaging\Contracts\AuditLog;
use Gajendrarahul\ReliableMessaging\Contracts\CircuitBreaker;
use Gajendrarahul\ReliableMessaging\Contracts\ClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Contracts\DeadlockDetector;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryPlanner;
use Gajendrarahul\ReliableMessaging\Contracts\DeliveryRepository;
use Gajendrarahul\ReliableMessaging\Contracts\DestinationGuard;
use Gajendrarahul\ReliableMessaging\Contracts\DnsResolver;
use Gajendrarahul\ReliableMessaging\Contracts\EndpointRepository;
use Gajendrarahul\ReliableMessaging\Contracts\EventPublisher;
use Gajendrarahul\ReliableMessaging\Contracts\HealthProbe;
use Gajendrarahul\ReliableMessaging\Contracts\HostTransaction;
use Gajendrarahul\ReliableMessaging\Contracts\InboundSecretProvider;
use Gajendrarahul\ReliableMessaging\Contracts\InboundSignatureVerifier;
use Gajendrarahul\ReliableMessaging\Contracts\InboxRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MessageRepository;
use Gajendrarahul\ReliableMessaging\Contracts\MessageSerializer;
use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Gajendrarahul\ReliableMessaging\Contracts\OutboxRecorder;
use Gajendrarahul\ReliableMessaging\Contracts\RandomSource;
use Gajendrarahul\ReliableMessaging\Contracts\RetryPolicy;
use Gajendrarahul\ReliableMessaging\Contracts\SecretCipher;
use Gajendrarahul\ReliableMessaging\Contracts\SecretGenerator;
use Gajendrarahul\ReliableMessaging\Contracts\SignatureSigner;
use Gajendrarahul\ReliableMessaging\Contracts\StatusReader;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantActivation;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionGuard;
use Gajendrarahul\ReliableMessaging\Contracts\TransactionRunner;
use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Contracts\WakeupNotifier;
use Gajendrarahul\ReliableMessaging\Contracts\WorkerDatabase;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\TenantFrom;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContextStack;
use Gajendrarahul\ReliableMessaging\Domain\Message\PayloadPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Observability\ConfigurationFacts;
use Gajendrarahul\ReliableMessaging\Domain\Security\IpRangePolicy;
use Gajendrarahul\ReliableMessaging\Domain\Security\Redactor;
use Gajendrarahul\ReliableMessaging\Domain\Security\UrlPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidConfiguration;
use Gajendrarahul\ReliableMessaging\Domain\Shared\IdGenerator;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenancyMode;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Domain\Transport\ResponseClassifier;
use Gajendrarahul\ReliableMessaging\Domain\Transport\RetryAfterParser;
use Gajendrarahul\ReliableMessaging\Infrastructure\Circuit\NoopCircuitBreaker;
use Gajendrarahul\ReliableMessaging\Infrastructure\Clock\SystemClock;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\CapabilityDetector;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\DbServerInfoProvider;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Capabilities\ServerInfoProvider;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\CircuitBreaker\DbCircuitBreaker;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Claiming\DbClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Claiming\MySqlSkipLockedClaimStrategy;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Claiming\PostgresSkipLockedClaimStrategy;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\CurrentDatabaseName;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\DbDeadlockDetector;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\DbHostTransaction;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\DbTransactionGuard;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\DbTransactionRunner;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\DbWorkerDatabase;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Dialect\SqlDialectFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\DbAttemptRepository;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\DbAuditLog;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\DbDeliveryRepository;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\DbEndpointRepository;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\DbHealthProbe;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\DbInboxRepository;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\DbMessageRepository;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\Repositories\DbStatusReader;
use Gajendrarahul\ReliableMessaging\Infrastructure\Database\TableNames;
use Gajendrarahul\ReliableMessaging\Infrastructure\Http\HttpTransportDriver;
use Gajendrarahul\ReliableMessaging\Infrastructure\Id\RamseyIdGenerator;
use Gajendrarahul\ReliableMessaging\Infrastructure\Observability\GuardedMetrics;
use Gajendrarahul\ReliableMessaging\Infrastructure\Observability\MeteredClaimStrategyFactory;
use Gajendrarahul\ReliableMessaging\Infrastructure\Observability\NullMetricsRecorder;
use Gajendrarahul\ReliableMessaging\Infrastructure\Observability\StructuredLogger;
use Gajendrarahul\ReliableMessaging\Infrastructure\Random\SecureRandomSource;
use Gajendrarahul\ReliableMessaging\Infrastructure\Redis\RedisPingProbe;
use Gajendrarahul\ReliableMessaging\Infrastructure\Redis\RedisWakeupNotifier;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\ConfigInboundSecretProvider;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\HmacSha256Signer;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\LaravelSecretCipher;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\SecretGenerator as RandomSecretGenerator;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\SsrfGuard;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\StandardWebhooksVerifier;
use Gajendrarahul\ReliableMessaging\Infrastructure\Security\SystemDnsResolver;
use Gajendrarahul\ReliableMessaging\Infrastructure\Serialization\JsonMessageSerializer;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\ConfigTenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\ConnectionIdentityCheck;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\NullTenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\SingleTenantResolver;
use Gajendrarahul\ReliableMessaging\Infrastructure\Tenancy\TenantScope;
use Gajendrarahul\ReliableMessaging\Infrastructure\Wakeup\NullWakeupNotifier;
use Gajendrarahul\ReliableMessaging\Laravel\Console\DiscardDeadLettersCommand;
use Gajendrarahul\ReliableMessaging\Laravel\Console\HealthCommand;
use Gajendrarahul\ReliableMessaging\Laravel\Console\InboxDiscardDeadLettersCommand;
use Gajendrarahul\ReliableMessaging\Laravel\Console\InboxPruneCommand;
use Gajendrarahul\ReliableMessaging\Laravel\Console\InboxRetryDeadLettersCommand;
use Gajendrarahul\ReliableMessaging\Laravel\Console\InboxWorkCommand;
use Gajendrarahul\ReliableMessaging\Laravel\Console\OutboxStatusCommand;
use Gajendrarahul\ReliableMessaging\Laravel\Console\OutboxWorkCommand;
use Gajendrarahul\ReliableMessaging\Laravel\Console\PruneCommand;
use Gajendrarahul\ReliableMessaging\Laravel\Console\RecoverExpiredCommand;
use Gajendrarahul\ReliableMessaging\Laravel\Console\RetryDeadLettersCommand;
use Gajendrarahul\ReliableMessaging\Laravel\Http\InboxController;
use Gajendrarahul\ReliableMessaging\Laravel\Http\Middleware\CorrelationMiddleware;
use Gajendrarahul\ReliableMessaging\Laravel\Http\Middleware\LimitInboxBody;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Log\LogManager;
use Illuminate\Redis\RedisManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

/**
 * Configuration is validated when a service is first resolved, so a broken
 * config does not stop unrelated requests or "vendor:publish".
 */
final class ReliableMessagingServiceProvider extends ServiceProvider
{
    public const CONFIG_KEY = 'reliable-messaging';

    public const CONFIG_PUBLISH_TAG = 'reliable-messaging-config';

    public const MIGRATIONS_PUBLISH_TAG = 'reliable-messaging-migrations';

    public const TENANT_INDEX_PUBLISH_TAG = 'reliable-messaging-tenant-claim-index';

    /** The container key of the recovery runner for inbox messages. */
    public const INBOX_RECOVERY_RUNNER = 'reliable-messaging.inbox_recovery_runner';

    /** Classes that take a PSR logger and get the structured one. */
    private const LOGGING_CLASSES = [
        AttemptCompletion::class,
        CapabilityDetector::class,
        CircuitGate::class,
        Classify::class,
        ConnectionIdentityCheck::class,
        DatabaseScopes::class,
        DbOutboxRecorder::class,
        DeliveryPipeline::class,
        EffectiveTimeouts::class,
        EndpointGate::class,
        InboxIngestor::class,
        InboxLeaseRecovery::class,
        InboxProcessorRunner::class,
        InboxWorkCommand::class,
        InboxWorker::class,
        LeaseRecovery::class,
        OutboxWorkCommand::class,
        OutboxWorker::class,
        RecoveryRunner::class,
        RedisWakeupNotifier::class,
        TenantScope::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(self::configPath(), self::CONFIG_KEY);

        $this->registerDatabase();
        $this->registerTenancy();
        $this->registerSecurity();
        $this->registerRecording();
        $this->registerDispatch();
        $this->registerInbox();
        $this->app->scoped(MessagingManager::class);
    }

    public function boot(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('messaging.correlation', CorrelationMiddleware::class);
        $this->checkInboxSources();
        $this->registerInboxRoute();

        if ($this->app->runningInConsole()) {
            $this->publishes(
                [self::configPath() => $this->app->configPath(self::CONFIG_KEY.'.php')],
                self::CONFIG_PUBLISH_TAG,
            );

            // Published, never auto-loaded: the host chooses where the tables go.
            $this->publishes($this->migrations(''), self::MIGRATIONS_PUBLISH_TAG);
            $this->publishes($this->migrations('optional/'), self::TENANT_INDEX_PUBLISH_TAG);

            $this->commands([
                OutboxWorkCommand::class,
                InboxWorkCommand::class,
                InboxPruneCommand::class,
                InboxRetryDeadLettersCommand::class,
                InboxDiscardDeadLettersCommand::class,
                RecoverExpiredCommand::class,
                RetryDeadLettersCommand::class,
                DiscardDeadLettersCommand::class,
                PruneCommand::class,
                OutboxStatusCommand::class,
                HealthCommand::class,
            ]);
        }
    }

    /**
     * Configured inbox sources are checked when the application boots, so a mistake stops a
     * deployment instead of surfacing as refused webhooks. An application with no sources is
     * left alone.
     */
    private function checkInboxSources(): void
    {
        $sources = $this->app->make(Repository::class)->get(self::CONFIG_KEY.'.inbox.sources', []);

        if (! is_array($sources) || $sources === []) {
            return;
        }

        $settings = $this->app->make(Settings::class);
        $provider = $this->app->make(InboundSecretProvider::class);

        // A provider of the host's own may keep secrets anywhere, so only the default is checked.
        if ($provider instanceof ConfigInboundSecretProvider) {
            $missing = $provider->withoutSecrets(array_keys($settings->inboxSources));

            if ($missing !== []) {
                throw InvalidConfiguration::forKey(
                    'inbox.sources.'.$missing[0].'.secrets',
                    'is empty, so every request to this source would be refused. List its secrets, or bind your own '.InboundSecretProvider::class.'.',
                );
            }

            $this->refuseSharedSecrets($settings);
        }
    }

    /**
     * The secrets of the configuration are the same for every tenant, and the signature does not
     * cover the tenant, which comes from the URL. A request captured on its way to one tenant
     * would then verify for all of them.
     */
    private function refuseSharedSecrets(Settings $settings): void
    {
        if ($settings->tenancyMode === TenancyMode::Single && ! $settings->inboxTenantParameter) {
            return;
        }

        foreach ($settings->inboxSources as $name => $source) {
            if ($source->tenantFrom !== TenantFrom::Fixed && ! $source->secretsSharedByTenants) {
                throw InvalidConfiguration::forKey(
                    "inbox.sources.{$name}.secrets",
                    'would be the same for every tenant, so a request signed for one tenant could be replayed to another. Bind your own '.InboundSecretProvider::class.' with a secret per tenant, or set "tenant" to "fixed:<id>". To accept the risk, set "secrets_shared_by_tenants" to true.',
                );
            }
        }
    }

    public static function configPath(): string
    {
        return dirname(__DIR__, 2).'/config/'.self::CONFIG_KEY.'.php';
    }

    public static function migrationsPath(): string
    {
        return dirname(__DIR__, 2).'/database/migrations';
    }

    /**
     * @return array<string, string> stub => destination
     */
    private function migrations(string $subdirectory): array
    {
        $paths = [];

        foreach (glob(self::migrationsPath().'/'.$subdirectory.'*.php.stub') ?: [] as $stub) {
            $paths[$stub] = $this->app->databasePath('migrations/'.basename($stub, '.stub'));
        }

        return $paths;
    }

    private function registerDatabase(): void
    {
        $this->app->bind(Settings::class, static function (Application $app): Settings {
            $config = $app->make(Repository::class)->get(self::CONFIG_KEY);

            return (new ConfigValidator)->validate(is_array($config) ? $config : []);
        });

        $this->app->bind(TableNames::class, static fn (Application $app): TableNames => new TableNames($app->make(Settings::class)->tablePrefix));
        $this->app->bind(ServerInfoProvider::class, DbServerInfoProvider::class);
        $this->app->singleton(IdGenerator::class, RamseyIdGenerator::class);
        $this->app->singleton(Clock::class, SystemClock::class);
        $this->registerObservability();

        $this->app->bind(TransactionGuard::class, static fn (Application $app): TransactionGuard => new DbTransactionGuard(
            $app->make(DatabaseManager::class),
            $app->make(StructuredLogger::class),
        ));
        $this->app->bind(TransactionRunner::class, static function (Application $app): TransactionRunner {
            $settings = $app->make(Settings::class);

            return new DbTransactionRunner(
                $app->make(DatabaseManager::class),
                $app->make(SqlDialectFactory::class),
                $app->make(EventPublisher::class),
                $app->make(TransactionGuard::class),
                $settings->pgsqlLockTimeout,
                $settings->pgsqlStatementTimeout,
            );
        });
    }

    private function registerSecurity(): void
    {
        $this->app->bind(SecretCipher::class, static fn (Application $app): SecretCipher => new LaravelSecretCipher(
            $app->make(StringEncrypter::class),
        ));
        $this->app->bind(SecretGenerator::class, RandomSecretGenerator::class);
        $this->app->bind(SignatureSigner::class, HmacSha256Signer::class);
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);

        $this->app->bind(InboundSignatureVerifier::class, static fn (Application $app): InboundSignatureVerifier => new StandardWebhooksVerifier(
            $app->make(Clock::class),
            $app->make(Settings::class)->signatureToleranceSeconds,
        ));
        // The secrets of each source, from inbox.sources.{name}.secrets. Boot checks the rest of a source (see checkInboxSources).
        $this->app->bind(InboundSecretProvider::class, static function (Application $app): InboundSecretProvider {
            $sources = $app->make(Repository::class)->get('reliable-messaging.inbox.sources', []);
            $secrets = [];

            foreach (is_array($sources) ? $sources : [] as $name => $source) {
                $listed = is_array($source) && is_array($source['secrets'] ?? null) ? $source['secrets'] : [];
                $secrets[(string) $name] = array_values(array_filter($listed, is_string(...)));
            }

            return new ConfigInboundSecretProvider($secrets);
        });

        $this->app->bind(DestinationGuard::class, static function (Application $app): DestinationGuard {
            $settings = $app->make(Settings::class);

            return new SsrfGuard(
                new UrlPolicy,
                new IpRangePolicy($settings->allowedCidrs, $settings->extraBlockedCidrs),
                $app->make(DnsResolver::class),
                $settings->allowInsecureHttp,
                $settings->allowedPorts,
            );
        });

        $this->app->bind(EndpointPolicy::class, static function (Application $app): EndpointPolicy {
            $settings = $app->make(Settings::class);

            return new EndpointPolicy(
                $settings->allowInsecureHttp,
                $settings->allowedPorts,
                $settings->httpTimeoutSeconds,
                $settings->httpConnectTimeoutSeconds,
                $settings->leaseSeconds,
                $settings->leaseSafetyMargin,
            );
        });
    }

    private function registerObservability(): void
    {
        $this->app->bind(HealthProbe::class, DbHealthProbe::class);
        $this->app->bind(BacklogCollector::class, static fn (Application $app): BacklogCollector => new BacklogCollector(
            $app->make(StatusReader::class),
            $app->make(MetricsRecorder::class),
        ));
        $this->app->bind(HealthChecker::class, static function (Application $app): HealthChecker {
            $settings = $app->make(Settings::class);

            return new HealthChecker(
                $app->make(DatabaseScopes::class),
                $app->make(HealthProbe::class),
                $app->make(SecretCipher::class),
                $app->make(Clock::class),
                new ConfigurationFacts($settings->allowInsecureHttp, $settings->httpProxy !== null, count($settings->allowedCidrs), $settings->circuit->enabled),
                $settings->redisEnabled ? new RedisPingProbe($app->make(RedisManager::class), $settings->redisConnection) : null,
            );
        });

        $this->app->singleton(StructuredLogger::class, static function (Application $app): StructuredLogger {
            $settings = $app->make(Settings::class)->observability;
            $channel = $settings->logChannel;
            $delegate = $channel === null
                ? $app->make(LoggerInterface::class)
                : $app->make(LogManager::class)->channel($channel);

            return new StructuredLogger($delegate, $settings->logSuccessAtInfo);
        });

        // Every class that takes a PSR logger logs through the structured one.
        foreach (self::LOGGING_CLASSES as $class) {
            $this->app->when($class)->needs(LoggerInterface::class)->give(StructuredLogger::class);
        }

        $this->app->singleton(MetricsRecorder::class, static function (Application $app): MetricsRecorder {
            $settings = $app->make(Settings::class)->observability;
            $class = $settings->metricsRecorder;

            return new GuardedMetrics(
                $class === null ? new NullMetricsRecorder : $app->make($class),
                $app->make(StructuredLogger::class),
                $app->make(Clock::class),
                $settings->eventTypeLabel,
            );
        });

        $this->app->bind(EventPublisher::class, static function (Application $app): EventPublisher {
            $settings = $app->make(Settings::class);

            return new MeteredEventPublisher(
                new LaravelEventPublisher($app->make(Dispatcher::class), $app->make(StructuredLogger::class)),
                new EventMetrics(
                    $app->make(MetricsRecorder::class),
                    array_keys($settings->inboxSources),
                    $settings->observability->eventTypeLabel,
                ),
                $settings->observability->deliverySucceededEvent,
            );
        });
    }

    private function registerRecording(): void
    {
        $this->app->bind(MessageSerializer::class, static fn (Application $app): MessageSerializer => new JsonMessageSerializer(
            $app->make(Settings::class)->includeTenantIdInEnvelope,
        ));
        $this->app->bind(MessageRepository::class, DbMessageRepository::class);
        $this->app->bind(EndpointRepository::class, DbEndpointRepository::class);
        $this->app->bind(AuditLog::class, DbAuditLog::class);
        $this->app->bind(DeliveryRepository::class, DbDeliveryRepository::class);
        $this->app->bind(InboxRepository::class, DbInboxRepository::class);
        $this->app->bind(HostTransaction::class, static fn (Application $app): HostTransaction => new DbHostTransaction(
            $app->make(DatabaseManager::class),
            static fn (): DatabaseTransactionsManager => $app->make('db.transactions'),
        ));
        $this->app->bind(DeliveryPlanner::class, static fn (Application $app): DeliveryPlanner => new DbDeliveryPlanner(
            $app->make(EndpointRepository::class),
            $app->make(IdGenerator::class),
            $app->make(Settings::class)->maxAttempts,
        ));
        $this->app->singleton(WakeupNotifier::class, static function (Application $app): WakeupNotifier {
            $settings = $app->make(Settings::class);

            return $settings->redisEnabled
                ? new RedisWakeupNotifier(
                    $app->make('redis'),
                    $settings->redisConnection,
                    $settings->redisKeyPrefix,
                    $app->make(Clock::class),
                    $app->make(StructuredLogger::class),
                )
                : new NullWakeupNotifier;
        });
        $this->app->scoped(MessageContextStack::class);

        $this->app->bind(RecordingConnection::class, static function (Application $app): RecordingConnection {
            $settings = $app->make(Settings::class);
            $database = $app->make(DatabaseManager::class);

            return new RecordingConnection(
                $settings->tenancyMode,
                $app->make(TenantContextResolver::class),
                static fn (): string => $settings->connection ?? (string) $database->getDefaultConnection(),
            );
        });

        $this->app->bind(EndpointManager::class, static fn (Application $app): EndpointManager => new EndpointManager(
            $app->make(TransactionRunner::class),
            $app->make(RecordingConnection::class),
            $app->make(EndpointRepository::class),
            $app->make(DeliveryRepository::class),
            $app->make(MessageRepository::class),
            $app->make(AuditLog::class),
            $app->make(EndpointPolicy::class),
            $app->make(DestinationGuard::class),
            $app->make(SecretCipher::class),
            $app->make(SecretGenerator::class),
            $app->make(IdGenerator::class),
            $app->make(Clock::class),
            $app->make(Settings::class)->secretRotationOverlapSeconds,
        ));

        // Scoped, because it holds the scoped tenant resolver and context stack.
        $this->app->scoped(OutboxRecorder::class, static function (Application $app): OutboxRecorder {
            $settings = $app->make(Settings::class);

            return new DbOutboxRecorder(
                $app->make(TenantContextResolver::class),
                $app->make(RecordingConnection::class),
                $app->make(HostTransaction::class),
                $app->make(MessageSerializer::class),
                $app->make(DeliveryPlanner::class),
                $app->make(MessageRepository::class),
                $app->make(DeliveryRepository::class),
                $app->make(MessageContextStack::class),
                $app->make(IdGenerator::class),
                $app->make(Clock::class),
                $app->make(EventPublisher::class),
                $app->make(WakeupNotifier::class),
                $app->make(StructuredLogger::class),
                new PayloadPolicy($settings->maxPayloadBytes),
                $settings->producer ?? self::defaultProducer($app),
                $settings->maxMetadataBytes,
            );
        });
    }

    /** What workers need. */
    private function registerInbox(): void
    {
        $this->app->bind(DeadlockDetector::class, DbDeadlockDetector::class);
        $this->app->bind(ProcessorRegistry::class, static fn (Application $app): ProcessorRegistry => new ProcessorRegistry(
            $app->make(Settings::class)->inboxProcessors,
            // A fresh instance for every message.
            static fn (string $class): object => $app->make($class),
        ));
        $this->app->bind(ProcessorOutcomeClassifier::class, static fn (Application $app): ProcessorOutcomeClassifier => new ProcessorOutcomeClassifier(
            $app->make(DeadlockDetector::class),
            new Redactor,
        ));
        $this->app->bind(InboxIngestor::class, static function (Application $app): InboxIngestor {
            $settings = $app->make(Settings::class);

            return new InboxIngestor(
                $settings->inboxSources,
                $settings->inboxMaxBodyBytes,
                $app->make(TenantContextResolver::class),
                $app->make(InboundSecretProvider::class),
                // The standard alias is whatever is bound to the contract, so a host can replace it.
                static fn (SourceDefinition $source): InboundSignatureVerifier => $source->verifier === SourceDefinition::STANDARD_WEBHOOKS
                    ? $app->make(InboundSignatureVerifier::class)
                    : self::verifierClass($app->make($source->verifier)),
                $app->make(TransactionRunner::class),
                $app->make(InboxRepository::class),
                $app->make(IdGenerator::class),
                $app->make(EventPublisher::class),
                $app->make(Clock::class),
                $app->make(StructuredLogger::class),
            );
        });
        $this->app->bind(InboxWorker::class, static function (Application $app): InboxWorker {
            $settings = $app->make(Settings::class);

            return new InboxWorker(
                $settings->tenancyMode,
                self::connectionName($app, $settings),
                $app->make(ClaimStrategyFactory::class),
                // Its own session settings: processors run on this connection and inherit the lock wait.
                new DbWorkerDatabase(
                    $app->make(DatabaseManager::class),
                    $app->make(DbClaimStrategyFactory::class),
                    $settings->inboxMysqlLockWaitTimeout,
                ),
                $app->make(TransactionGuard::class),
                $app->make(TenantActivation::class),
                $app->make(TenantConnectionResolver::class),
                $app->make(TenantDatabaseManager::class),
                $app->make(InboxLeaseRecovery::class),
                $app->make(InboxProcessorRunner::class),
                $app->make(InboxRepository::class),
                $app->make(EventPublisher::class),
                $app->make(Clock::class),
                $app->make(StructuredLogger::class),
                $settings->inboxLeaseSeconds,
                $settings->recoveryBatch,
                $settings->failedTenantBackoffSeconds,
                $settings->maxConsecutiveInternalErrors,
            );
        });
        $this->app->bind(InboxPruner::class, static fn (Application $app): InboxPruner => new InboxPruner(
            $app->make(TransactionRunner::class),
            $app->make(InboxRepository::class),
            $app->make(Clock::class),
        ));
        $this->app->bind(InboxDeadLetterManager::class, static fn (Application $app): InboxDeadLetterManager => new InboxDeadLetterManager(
            $app->make(TransactionRunner::class),
            $app->make(InboxRepository::class),
            $app->make(AuditLog::class),
            $app->make(Clock::class),
            $app->make(Settings::class)->inboxMaxAttempts,
        ));
        $this->app->bind(InboxLeaseRecovery::class, static fn (Application $app): InboxLeaseRecovery => new InboxLeaseRecovery(
            $app->make(TransactionRunner::class),
            $app->make(ClaimStrategyFactory::class),
            $app->make(InboxRepository::class),
            $app->make(AuditLog::class),
            new BoundedRetryPolicy($app->make(RetryPolicy::class)),
            $app->make(Clock::class),
            $app->make(StructuredLogger::class),
            $app->make(MetricsRecorder::class),
            $app->make(Settings::class)->recoveryBatch,
        ));
        $this->app->bind(InboxProcessorRunner::class, static function (Application $app): InboxProcessorRunner {
            $settings = $app->make(Settings::class);

            return new InboxProcessorRunner(
                $app->make(TransactionRunner::class),
                $app->make(InboxRepository::class),
                $app->make(ProcessorRegistry::class),
                $app->make(ProcessorOutcomeClassifier::class),
                new BoundedRetryPolicy($app->make(RetryPolicy::class)),
                $app->make(HostTransaction::class),
                $app->make(WorkerDatabase::class),
                $app->make(MessageContextStack::class),
                $app->make(Clock::class),
                $app->make(StructuredLogger::class),
                $app->make(MetricsRecorder::class),
                $settings->unhandledEventPolicy,
                $settings->inboxLeaseSeconds,
            );
        });
    }

    private static function verifierClass(object $verifier): InboundSignatureVerifier
    {
        return $verifier instanceof InboundSignatureVerifier
            ? $verifier
            : throw new InvalidConfiguration('An inbox verifier must implement '.InboundSignatureVerifier::class.'.');
    }

    /**
     * POST /{prefix}/{source}, or /{prefix}/{tenant}/{source}. Left out when there is no source to receive for.
     */
    private function registerInboxRoute(): void
    {
        $config = $this->app->make(Repository::class);

        if ($this->app->routesAreCached() || $config->get(self::CONFIG_KEY.'.inbox.sources', []) === []) {
            return;
        }

        $settings = $this->app->make(Settings::class);

        if (! $settings->inboxRouteEnabled) {
            return;
        }

        $path = trim($settings->inboxRoutePrefix, '/').($settings->inboxTenantParameter ? '/{tenant}' : '').'/{source}';

        $this->app->make(Router::class)
            ->post($path, InboxController::class)
            ->where('source', '[A-Za-z0-9][A-Za-z0-9_.-]{0,99}')
            // The limit first, so that an oversized body is never read.
            ->middleware([LimitInboxBody::class, ...$settings->inboxRouteMiddleware])
            ->name('reliable-messaging.inbox');
    }

    private function registerDispatch(): void
    {
        $this->app->bind(AttemptRepository::class, DbAttemptRepository::class);
        $this->app->bind(CircuitBreaker::class, static function (Application $app): CircuitBreaker {
            $circuit = $app->make(Settings::class)->circuit;

            // Off only for diagnostics: everything is allowed and nothing is stored.
            return $circuit->enabled
                ? new DbCircuitBreaker(
                    $app->make(DatabaseManager::class),
                    $app->make(TableNames::class),
                    $app->make(SqlDialectFactory::class),
                    $circuit,
                    $app->make(IdGenerator::class),
                )
                : new NoopCircuitBreaker;
        });
        $this->app->singleton(TransportDriver::class, static function (Application $app): TransportDriver {
            $settings = $app->make(Settings::class);

            return new HttpTransportDriver($settings->httpProxy, $settings->httpCaBundle);
        });
        $this->app->bind(TenantActivation::class, static fn (Application $app): TenantActivation => $app->make(TenantScope::class));
        $this->app->bind(RandomSource::class, SecureRandomSource::class);
        $this->app->bind(RetryPolicy::class, static function (Application $app): RetryPolicy {
            $settings = $app->make(Settings::class);

            return new ExponentialJitterRetryPolicy(
                $app->make(RandomSource::class),
                $settings->retryInitialDelaySeconds,
                $settings->retryMultiplier,
                $settings->retryMaxDelaySeconds,
                $settings->retryHonorRetryAfter,
                $settings->retryAfterMaxSeconds,
            );
        });

        // Scoped: they remember which servers and sessions have been checked.
        $this->app->scoped(DbClaimStrategyFactory::class, static fn (Application $app): DbClaimStrategyFactory => new DbClaimStrategyFactory(
            $app->make(DatabaseManager::class),
            $app->make(CapabilityDetector::class),
            [$app->make(PostgresSkipLockedClaimStrategy::class), $app->make(MySqlSkipLockedClaimStrategy::class)],
        ));
        $this->app->bind(ClaimStrategyFactory::class, static fn (Application $app): ClaimStrategyFactory => new MeteredClaimStrategyFactory(
            $app->make(DbClaimStrategyFactory::class),
            $app->make(MetricsRecorder::class),
        ));
        $this->app->scoped(WorkerDatabase::class, static fn (Application $app): WorkerDatabase => new DbWorkerDatabase(
            $app->make(DatabaseManager::class),
            $app->make(DbClaimStrategyFactory::class),
            $app->make(Settings::class)->mysqlLockWaitTimeout,
        ));

        $this->app->bind(DeliveryPipeline::class, static function (Application $app): DeliveryPipeline {
            $settings = $app->make(Settings::class);
            $logger = $app->make(StructuredLogger::class);
            $completion = new AttemptCompletion(
                $app->make(TransactionRunner::class),
                $app->make(DeliveryRepository::class),
                $app->make(AttemptRepository::class),
                $app->make(MessageRepository::class),
                $app->make(CircuitBreaker::class),
                new BoundedRetryPolicy($app->make(RetryPolicy::class)),
                $app->make(EventPublisher::class),
                $app->make(Clock::class),
                $logger,
            );

            $deferral = new Deferral(
                $app->make(TransactionRunner::class),
                $app->make(DeliveryRepository::class),
                $app->make(MessageRepository::class),
                $app->make(Clock::class),
                $app->make(EventPublisher::class),
                $logger,
                $settings->maxDeferralSeconds,
            );

            return new DeliveryPipeline(
                new LoadDeliveryContext($app->make(MessageRepository::class), $app->make(EndpointRepository::class)),
                new EndpointGate(
                    $app->make(TransactionRunner::class),
                    $app->make(DeliveryRepository::class),
                    $app->make(MessageRepository::class),
                    $app->make(Clock::class),
                    $deferral,
                    $settings->endpointDisabledDeferSeconds,
                ),
                new CircuitGate(
                    $app->make(CircuitBreaker::class),
                    $app->make(RandomSource::class),
                    $app->make(Clock::class),
                    $app->make(EventPublisher::class),
                    $deferral,
                ),
                new BeginAttempt($app->make(DeliveryRepository::class), $settings->leaseSeconds),
                new BuildRequest($app->make(MessageSerializer::class), $app->make(Clock::class), $settings->httpUserAgent),
                new Sign($app->make(EndpointRepository::class), $app->make(SecretCipher::class), $app->make(SignatureSigner::class)),
                new ResolveDestination($app->make(DestinationGuard::class)),
                new Send(
                    $app->make(TransportDriver::class),
                    new EffectiveTimeouts(
                        $settings->httpConnectTimeoutSeconds,
                        $settings->httpTimeoutSeconds,
                        $settings->leaseSeconds,
                        $settings->leaseSafetyMargin,
                        $logger,
                    ),
                    $settings->httpMaxResponseBytes,
                    $settings->httpExcerptBytes,
                ),
                new Classify(
                    new ResponseClassifier($settings->retryStatusOverrides),
                    new RetryAfterParser,
                    new Redactor,
                    $app->make(Clock::class),
                    $logger,
                    $settings->httpExcerptBytes,
                ),
                new Complete($completion),
                $completion,
                $app->make(WorkerDatabase::class),
                $app->make(TransactionGuard::class),
                $logger,
                $app->make(MetricsRecorder::class),
            );
        });

        $this->app->bind(DeadLetterManager::class, static fn (Application $app): DeadLetterManager => new DeadLetterManager(
            $app->make(TransactionRunner::class),
            $app->make(RecordingConnection::class),
            $app->make(DeliveryRepository::class),
            $app->make(AttemptRepository::class),
            $app->make(MessageRepository::class),
            $app->make(EndpointRepository::class),
            $app->make(AuditLog::class),
            $app->make(Clock::class),
            $app->make(Settings::class)->maxAttempts,
        ));
        $this->app->bind(Pruner::class, static fn (Application $app): Pruner => new Pruner(
            $app->make(TransactionRunner::class),
            $app->make(MessageRepository::class),
            $app->make(Clock::class),
        ));

        $this->app->bind(LeaseRecovery::class, static fn (Application $app): LeaseRecovery => new LeaseRecovery(
            $app->make(TransactionRunner::class),
            $app->make(ClaimStrategyFactory::class),
            $app->make(DeliveryRepository::class),
            $app->make(AttemptRepository::class),
            $app->make(MessageRepository::class),
            $app->make(AuditLog::class),
            new BoundedRetryPolicy($app->make(RetryPolicy::class)),
            $app->make(Clock::class),
            $app->make(StructuredLogger::class),
            $app->make(MetricsRecorder::class),
            $app->make(Settings::class)->recoveryBatch,
        ));

        $this->app->bind(OutboxWorker::class, static function (Application $app): OutboxWorker {
            $settings = $app->make(Settings::class);

            return new OutboxWorker(
                $settings->tenancyMode,
                self::connectionName($app, $settings),
                $app->make(ClaimStrategyFactory::class),
                $app->make(WorkerDatabase::class),
                $app->make(TransactionGuard::class),
                $app->make(TenantActivation::class),
                $app->make(TenantConnectionResolver::class),
                $app->make(TenantDatabaseManager::class),
                $app->make(LeaseRecovery::class),
                $app->make(DeliveryPipeline::class),
                $app->make(DeliveryRepository::class),
                $app->make(WakeupNotifier::class),
                $app->make(EventPublisher::class),
                $app->make(Clock::class),
                $app->make(StructuredLogger::class),
                $settings->leaseSeconds,
                $settings->recoveryBatch,
                $settings->failedTenantBackoffSeconds,
                $settings->idleDisconnectSeconds,
                $settings->maxConsecutiveInternalErrors,
                $app->make(BacklogCollector::class),
                $settings->observability->metricsRecorder === null ? 0 : $settings->observability->backlogCollectIntervalSeconds,
            );
        });

        $this->app->bind(StatusReader::class, DbStatusReader::class);
        $this->app->bind(StatusReporter::class, static fn (Application $app): StatusReporter => new StatusReporter(
            $app->make(DatabaseScopes::class),
            $app->make(StatusReader::class),
        ));

        $this->app->bind(DatabaseScopes::class, static function (Application $app): DatabaseScopes {
            $settings = $app->make(Settings::class);

            return new DatabaseScopes(
                $settings->tenancyMode,
                self::connectionName($app, $settings),
                $app->make(TenantDatabaseManager::class),
                $app->make(TenantConnectionResolver::class),
                $app->make(TenantActivation::class),
                $app->make(WorkerDatabase::class),
                $app->make(StructuredLogger::class),
            );
        });

        $this->app->bind(RecoveryRunner::class, static fn (Application $app): RecoveryRunner => self::recoveryRunner(
            $app,
            static fn (TenantContext $scope, RecoveryRequest $request): RecoveryCounts => $app->make(LeaseRecovery::class)->recover($scope, $request),
        ));
        $this->app->bind(self::INBOX_RECOVERY_RUNNER, static fn (Application $app): RecoveryRunner => self::recoveryRunner(
            $app,
            static fn (TenantContext $scope, RecoveryRequest $request): RecoveryCounts => $app->make(InboxLeaseRecovery::class)->recover($scope, $request),
        ));
    }

    /**
     * @param  \Closure(TenantContext, RecoveryRequest): RecoveryCounts  $recover
     */
    private static function recoveryRunner(Application $app, \Closure $recover): RecoveryRunner
    {
        $settings = $app->make(Settings::class);

        return new RecoveryRunner(
            $settings->tenancyMode,
            self::connectionName($app, $settings),
            $app->make(TenantDatabaseManager::class),
            $app->make(TenantConnectionResolver::class),
            $app->make(TenantActivation::class),
            $app->make(WorkerDatabase::class),
            $recover,
            $app->make(StructuredLogger::class),
        );
    }

    private static function connectionName(Application $app, Settings $settings): string
    {
        return $settings->connection ?? (string) $app->make(DatabaseManager::class)->getDefaultConnection();
    }

    /** config('app.name'), slugified. */
    private static function defaultProducer(Application $app): string
    {
        $name = $app->make(Repository::class)->get('app.name');
        $slug = substr(Str::slug(is_string($name) ? $name : ''), 0, 100);

        return $slug === '' ? 'laravel' : $slug;
    }

    private function registerTenancy(): void
    {
        // Scoped, so nothing carries over between Octane requests or queue jobs.
        $this->app->scoped(TenantContextResolver::class, function (Application $app): TenantContextResolver {
            $settings = $app->make(Settings::class);

            return $settings->contextResolver === null
                ? new SingleTenantResolver($app->make(DatabaseManager::class), $settings->connection)
                : $this->custom($app, $settings->contextResolver, TenantContextResolver::class);
        });

        $this->app->scoped(TenantConnectionResolver::class, function (Application $app): TenantConnectionResolver {
            $settings = $app->make(Settings::class);

            return $settings->connectionResolver === null
                ? new ConfigTenantConnectionResolver($app->make(DatabaseManager::class), $settings->connection)
                : $this->custom($app, $settings->connectionResolver, TenantConnectionResolver::class);
        });

        $this->app->scoped(TenantDatabaseManager::class, function (Application $app): TenantDatabaseManager {
            $settings = $app->make(Settings::class);

            return $settings->databaseManager === null
                ? new NullTenantDatabaseManager
                : $this->custom($app, $settings->databaseManager, TenantDatabaseManager::class);
        });

        $this->app->scoped(TenantScope::class, static function (Application $app): TenantScope {
            $settings = $app->make(Settings::class);
            $database = $app->make(DatabaseManager::class);
            $separate = $settings->tenancyMode === TenancyMode::Separate;

            return new TenantScope(
                $app->make(TenantDatabaseManager::class),
                $app->make(ConnectionIdentityCheck::class),
                $app->make(StructuredLogger::class),
                // Only separate mode has per-tenant connections to close.
                $separate ? static function (string $connection) use ($database): void {
                    $database->purge($connection);
                } : null,
                $settings->purgeOnDeactivate ? 0 : $settings->maxOpenTenantConnections,
            );
        });

        $this->app->bind(ConnectionIdentityCheck::class, static fn (Application $app): ConnectionIdentityCheck => new ConnectionIdentityCheck(
            $app->make(DatabaseManager::class),
            $app->make(CurrentDatabaseName::class),
            $app->make(StructuredLogger::class),
        ));
    }

    /**
     * @template T of object
     *
     * @param  class-string  $class
     * @param  class-string<T>  $contract
     * @return T
     */
    private function custom(Application $app, string $class, string $contract): object
    {
        $instance = $app->make($class);

        if (! $instance instanceof $contract) {
            throw new \LogicException(sprintf('%s does not implement %s.', $class, $contract));
        }

        return $instance;
    }
}
