# Facade Design

`Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging` proxies to `Gajendrarahul\ReliableMessaging\Laravel\MessagingManager`, which is bound as **scoped**, so Octane and queue workers get a new one for each request or job. The manager holds **no tenant state**. Every call either resolves the tenant on the spot or takes it as an argument.

## Methods

| Method | Signature | Behavior | Errors |
|---|---|---|---|
| `record` | `record(OutboxableEvent $event, ?RecordOptions $options = null): RecordedMessage` | Delegates to `OutboxRecorder` | See [contracts](contracts.md#outboxrecorder-public-rule-a-dboutboxrecorder-testingfakeoutboxrecorder) |
| `transaction` | `transaction(callable $callback, ?string $connection = null, int $attempts = 1): mixed` | `DB::connection($resolved)->transaction($callback, $attempts)`, where `$resolved` follows the recording-connection precedence. Hosts should use it so the business writes and `record()` share a connection. | Re-throws the callback's exceptions |
| `endpoints` | `endpoints(): EndpointManager` | Endpoint CRUD, rotation, enable, disable, archive | `InvalidEndpointConfiguration`, `TenantContextMissing` |
| `deadLetters` | `deadLetters(): DeadLetterManager` | Outbound inspection, replay, discard (the inbox has its own manager, below) | n/a |
| `withContext` | `withContext(MessageContext $ctx, callable $callback): mixed` | Pushes a correlation and causation context for nested `record()` calls, and pops it in `finally` | n/a |
| `context` | `context(): MessageContext` | Current context (a fresh correlation id if none) | n/a |
| `fake` | `fake(): MessagingFake` | Binds an in-memory `OutboxRecorder` in the container (so injected recorders are faked too) and returns the `MessagingFake`. A second call starts again with nothing recorded. See [test-utilities](../testing/test-utilities.md) | n/a |
| `assertRecorded` / `assertNotRecorded` / `assertRecordedTimes` / `assertNothingRecorded` | Available after `fake()` | PHPUnit assertions | `AssertionFailedError` |

### EndpointManager

`create(TenantContext, EndpointDefinition, string $actor): CreatedEndpoint` (includes the one-time plaintext secret) · `update(TenantContext, EndpointId, EndpointChanges, string $actor): EndpointView` · `enable`/`disable(TenantContext, EndpointId, string $actor): EndpointView` · `archive(TenantContext, EndpointId, string $actor, string $reason)` · `rotateSecret(TenantContext, EndpointId, string $actor, ?int $overlapSeconds = null, ?string $newSecret = null): RotatedSecret` · `find(TenantContext, EndpointId): ?EndpointView` · `list(TenantContext, bool $includeArchived = false): list<EndpointView>`.

`EndpointView` never includes a secret. Every mutating call writes `messaging_audit_log` in the same transaction and increments `config_version`.

### DeadLetterManager

`outbound(TenantContext, ?DeadLetterFilter $filter = null, int $limit = 100, ?string $cursor = null): Page<DeadLetterView>` · `outboundAttempts(TenantContext, DeliveryId): list<AttemptView>` · `replayOutbound(TenantContext, list<DeliveryId>|DeadLetterFilter, string $actor, string $reason, ?int $attemptBudget = null, int $spreadSeconds = 0, int $limit = 1000): ReplayResult` · `payload(TenantContext, MessageId): string` (explicit payload access, kept out of the views) · `discardOutbound(TenantContext, list<DeliveryId>|DeadLetterFilter, string $actor, string $reason, int $limit = 1000): DiscardResult` · `select(TenantContext, list<DeliveryId>|DeadLetterFilter, int $limit = 1000): list<DeliveryId>` (what a replay or discard would act on; changes nothing).

### InboxDeadLetterManager

The inbox has a separate manager, `Application\Inbox\InboxDeadLetterManager`. The facade does not reach it: use the `inbox:*-dead-letters` commands, or resolve it from the container.

`list(TenantContext, ?InboxDeadLetterFilter $filter = null, int $limit = 100, ?InboxDeadLetterCursor $after = null)` · `select(TenantContext, list<string>|InboxDeadLetterFilter, int $limit = 1000)` · `replay(TenantContext, list<string>|InboxDeadLetterFilter, string $actor, string $reason, ?int $attemptBudget = null, int $spreadSeconds = 0, int $limit = 1000)` · `discard(TenantContext, list<string>|InboxDeadLetterFilter, string $actor, string $reason, int $limit = 1000)`. All four return arrays.

## Why a facade plus a manager, rather than many facades

- One discoverable entry point keeps the public API small (G8).
- The manager is injectable (`MessagingManager`) for hosts that avoid facades.
- Sub-managers (`endpoints()`, `deadLetters()`) group operator APIs that application code rarely needs, which keeps `record()` prominent.

## Container bindings (service provider)

| Abstract | Concrete | Lifetime |
|---|---|---|
| `MessagingManager`, `MessageContextStack` | themselves | scoped |
| `OutboxRecorder` | `DbOutboxRecorder` | scoped |
| `MessageClaimStrategy` | chosen by `ClaimStrategyFactory` after the capability check, **per connection** (cached per connection name) | scoped factory (`DbClaimStrategyFactory`) |
| `WorkerDatabase`, `TenantScope` | `DbWorkerDatabase`, `TenantScope` | scoped |
| `TenantContextResolver`, `TenantConnectionResolver`, `TenantDatabaseManager` | From config `tenancy.resolvers.*` or defaults per mode | scoped (implementations must not keep state between tenants; see [tenant-context](../tenancy/tenant-context.md)) |
| `RetryPolicy` | `ExponentialJitterRetryPolicy` | a new instance each time |
| `TransportDriver` | `HttpTransportDriver` | singleton |
| `WakeupNotifier` | `RedisWakeupNotifier` if `redis.enabled`, else `NullWakeupNotifier` | singleton |
| `MetricsRecorder` | From `observability.metrics_recorder` (default `NullMetricsRecorder`), wrapped in `GuardedMetrics` | singleton |
| `Clock`, `IdGenerator`, `StructuredLogger` | `SystemClock`, `RamseyIdGenerator`, `StructuredLogger` | singleton |

Everything else is a new instance each time. `LongLivedBindingsTest` lists every singleton and fails when one is added without a review.
