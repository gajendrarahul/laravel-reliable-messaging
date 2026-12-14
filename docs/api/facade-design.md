# Facade Design

`Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging` proxies to `Gajendrarahul\ReliableMessaging\Laravel\MessagingManager`, which is bound as a singleton. The manager holds **no tenant state**. Every call either resolves the tenant on the spot or takes it as an argument.

## Methods

| Method | Signature | Behavior | Errors |
|---|---|---|---|
| `record` | `record(OutboxableEvent $event, ?RecordOptions $options = null): RecordedMessage` | Delegates to `OutboxRecorder` | See [contracts](contracts.md#outboxrecorder-public-rule-a-dboutboxrecorder-testingfakeoutboxrecorder) |
| `transaction` | `transaction(callable $callback, ?string $connection = null, int $attempts = 1): mixed` | `DB::connection($resolved)->transaction($callback, $attempts)`, where `$resolved` follows the recording-connection precedence. Hosts should use it so the business writes and `record()` share a connection. | Re-throws the callback's exceptions |
| `endpoints` | `endpoints(): EndpointManager` | Endpoint CRUD, rotation, enable, disable, archive | `InvalidEndpointConfiguration`, `TenantContextMissing` |
| `deadLetters` | `deadLetters(): DeadLetterManager` | Outbound and inbound inspection, replay, discard | n/a |
| `withContext` | `withContext(MessageContext $ctx, callable $callback): mixed` | Pushes a correlation and causation context for nested `record()` calls, and pops it in `finally` | n/a |
| `context` | `context(): MessageContext` | Current context (a fresh correlation id if none) | n/a |
| `fake` | `fake(): MessagingFake` | Binds an in-memory `OutboxRecorder` in the container (so injected recorders are faked too) and returns the `MessagingFake`. A second call starts again with nothing recorded. See [test-utilities](../testing/test-utilities.md) | n/a |
| `assertRecorded` / `assertNotRecorded` / `assertRecordedTimes` / `assertNothingRecorded` | Available after `fake()` | PHPUnit assertions | `AssertionFailedError` |

### EndpointManager

`create(TenantContext, EndpointDefinition, string $actor): CreatedEndpoint` (includes the one-time plaintext secret) · `update(TenantContext, EndpointId, EndpointChanges, string $actor): EndpointView` · `enable`/`disable(TenantContext, EndpointId, string $actor)` · `archive(TenantContext, EndpointId, string $actor, string $reason)` · `rotateSecret(TenantContext, EndpointId, string $actor, ?int $overlapSeconds = null, ?string $newSecret = null): RotatedSecret` · `find(TenantContext, EndpointId): ?EndpointView` · `list(TenantContext, bool $includeArchived = false): list<EndpointView>`.

`EndpointView` never includes a secret. Every mutating call writes `messaging_audit_log` in the same transaction and increments `config_version`.

### DeadLetterManager

`outbound(TenantContext, DeadLetterFilter, int $limit = 100, ?string $cursor = null): Page<DeadLetterView>` · `outboundAttempts(TenantContext, DeliveryId): list<AttemptView>` · `replayOutbound(TenantContext, list<DeliveryId>|DeadLetterFilter, string $actor, string $reason, ?int $attemptBudget = null, int $spreadSeconds = 0, int $limit = 1000): ReplayResult` · `payload(TenantContext, MessageId): string` (explicit payload access, kept out of the views) · `discardOutbound(TenantContext, list<DeliveryId>|DeadLetterFilter, string $actor, string $reason, int $limit = 1000): DiscardResult` · `select(TenantContext, list<DeliveryId>|DeadLetterFilter, int $limit = 1000): list<DeliveryId>` (what a replay or discard would act on; changes nothing) and, from P8, the inbound equivalents `inbound`, `inboundAttempts`, `replayInbound`, `discardInbound`.

## Why a facade plus a manager, rather than many facades

- One discoverable entry point keeps the public API small (G8).
- The manager is injectable (`MessagingManager`) for hosts that avoid facades.
- Sub-managers (`endpoints()`, `deadLetters()`) group operator APIs that application code rarely needs, which keeps `record()` prominent.

## Container bindings (service provider)

| Abstract | Concrete | Lifetime |
|---|---|---|
| `OutboxRecorder` | `DbOutboxRecorder` | singleton (stateless) |
| `MessageClaimStrategy` | chosen by `ClaimStrategyFactory` after the capability check, **per connection** (cached per connection name) | singleton factory |
| `TenantContextResolver`, `TenantConnectionResolver`, `TenantDatabaseManager` | From config `tenancy.resolvers.*` or defaults per mode | singleton (implementations must be stateless or request-scoped; see [tenant-context](../tenancy/tenant-context.md)) |
| `RetryPolicy` | `ExponentialJitterRetryPolicy` | singleton |
| `TransportDriver` | `HttpTransportDriver` | singleton |
| `WakeupNotifier` | `RedisWakeupNotifier` if `redis.enabled`, else `NullWakeupNotifier` | singleton |
| `MetricsRecorder` | From `observability.metrics_recorder` (default `NullMetricsRecorder`) | singleton |
