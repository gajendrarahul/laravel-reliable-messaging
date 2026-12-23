# Component Design

The source tree is under `src/`, with namespace root `Gajendrarahul\ReliableMessaging\` (OD-01, decided). Each module below lists its namespace, responsibility, main classes, allowed dependencies and the phase that builds it. [dependency-rules](dependency-rules.md) gives the layer each module belongs to and how the rules are enforced.

| # | Module | Namespace | Layer | Phase |
|---|---|---|---|---|
| 1 | Contracts | `Contracts\` | Contracts | P0–P8 (incremental) |
| 2 | Core Domain | `Domain\Shared\` | Domain | P1–P2 |
| 3 | Messages | `Domain\Message\` | Domain | P2 |
| 4 | Deliveries | `Domain\Delivery\` | Domain | P3–P4 |
| 5 | Inbox | `Domain\Inbox\` | Domain | P8 |
| 6 | Database | `Infrastructure\Database\` | Infrastructure | P1 |
| 7 | Repositories | `Infrastructure\Database\Repositories\` | Infrastructure | P2–P8 |
| 8 | Database Claiming | `Infrastructure\Database\Claiming\` | Infrastructure | P4 |
| 9 | Tenancy | `Domain\Tenancy\` (values) + `Infrastructure\Tenancy\` | Domain + Infrastructure | P1 |
| 10 | Dispatcher | `Application\Dispatch\` | Application | P4 |
| 11 | Delivery Pipeline | `Application\Pipeline\` | Application | P5 |
| 12 | HTTP Transport | `Infrastructure\Http\` | Infrastructure | P5 |
| 13 | Retry | `Domain\Retry\` (values) + `Application\Retry\` (policies) | Domain + Application | P4 (contract and interim) / P6 (policy) |
| 14 | Circuit Breaker | `Domain\Circuit\` (state machine) + `Infrastructure\Database\CircuitBreaker\` | Domain + Infrastructure | P9 |
| 15 | Security | `Domain\Security\` (policies) + `Infrastructure\Security\` | Domain + Infrastructure | P3, P5, P7 |
| 16 | Serialization | `Infrastructure\Serialization\` | Infrastructure | P2 |
| 17 | Events | `Events\` | Contracts-level DTOs | P2–P10 |
| 18 | Console | `Laravel\Console\` | Integration | P4–P10 |
| 19 | Observability | `Application\Observability\` + `Infrastructure\Observability\` | Application + Infrastructure | P10 |
| 20 | Testing | `Testing\` | Integration (dev-facing) | P10 |
| 21 | Laravel Integration | `Laravel\` | Integration | P0 (skeleton) → P10 |

---

### 1. Contracts (`Contracts\`)
The interfaces specified in [contracts](../api/contracts.md). Pure PHP. Depends only on Domain value objects. **Stability:** public, covered by semantic versioning.

### 2. Core Domain (`Domain\Shared\`)
Value objects and primitives: `MessageId`, `DeliveryId`, `EndpointId`, `LeaseToken`, `EventType` (validates the pattern), `FailureClass` (enum), `BoundedText`, `EventBuffer`, `Clock` (interface, used only for in-process time such as durations; DB time is used for state), `IdGenerator` (interface; the default implementation uses ramsey/uuid v7), the `MessagingException` hierarchy. Inbox message, worker, correlation and causation ids are plain strings. It has no Laravel, PDO, Guzzle or Redis imports.

### 3. Messages (`Domain\Message\`)
`MessageDraft` (what the recorder builds from an `OutboxableEvent` plus `MessageContext`), `MessageRecord` (a stored row read model), `MessageStatus` (enum), `MessageSettlement` (a pure function: list of delivery statuses → message status), `MessageContext` (correlation and causation, immutable, propagated through `MessageContextStack`), `PayloadPolicy` (size limit, JSON depth ≤ 64).

### 4. Deliveries (`Domain\Delivery\`)
`DeliveryStatus` (enum), `PlannedDelivery`, `LeasedDelivery`, `ClaimTarget`, `ClaimRequest`, `ClaimBatch`, `SubscriptionMatcher` (exact, prefix `x.*`, `*`), `DeliveryPlan` (deterministic: endpoints sorted by id, one delivery each), `AttemptOutcome` (enum), `CompletionCommand` (the data T4 needs), `DeferReason` (enum: `circuit_open`, `probe_in_progress`, `endpoint_disabled`, `tenant_unavailable`).

### 5. Inbox (`Domain\Inbox\`)
`InboxStatus`, `SourceDefinition` (name, verifier, idempotency strategy, tenant strategy, event-type extractor, max attempts), `IdempotencyStrategy` (enum: `header`, `payload_path`, `body_hash`), `InboxMessage` (read model handed to processors), `ProcessingContext`, `InboundRequest`, `VerificationResult`, `UnhandledEventPolicy` (enum: `dead_letter`, `skip`). The exception `PermanentProcessingFailure` is in `Domain\Shared\Exception`.

### 6. Database (`Infrastructure\Database\`)
`SqlDialect` interface with `PostgresDialect` and `MySqlDialect` (db-now expression, interval arithmetic, upsert syntax, isolation statement, lock timeout statement); `DatabaseCapabilities` + `PostgresCapabilities` + `MySqlCapabilities` (the startup checks in the strategy docs); `DbTransactionRunner` (runs LRM-owned transactions: isolation, `SET LOCAL` timeouts, the after-commit event buffer); migrations (published stubs); `TableNames` (prefix support); `DbHostTransaction`, `DbWorkerDatabase`, `DbDeadlockDetector`.

### 7. Repositories (`Infrastructure\Database\Repositories\`)
`DbMessageRepository`, `DbDeliveryRepository`, `DbEndpointRepository`, `DbAttemptRepository`, `DbInboxRepository`, `DbAuditLog`, and the read-only `DbStatusReader` and `DbHealthProbe`. They use the query builder and raw SQL through `SqlDialect`. **No Eloquent** (ADR-012). Every public method takes `TenantContext` as its first argument (the `TenantAwareRepository` rule). Every conditional update returns `bool` (affected = 1) or throws.

### 8. Database Claiming (`Infrastructure\Database\Claiming\`)
`PostgresSkipLockedClaimStrategy`, `MySqlSkipLockedClaimStrategy` (both implement `MessageClaimStrategy`), `ClaimTarget` (deliveries | inbox: table, status names, index name), `DbClaimStrategyFactory` (picks by driver **after** the capability check passes, and throws `UnsupportedDatabase` otherwise; no fallback).

### 9. Tenancy
Domain: `TenantContext` (tenantId, connectionName), `TenancyMode` (enum `single`, `shared`, `separate`). Infrastructure: `SingleTenantResolver`, `ConfigTenantConnectionResolver`, `NullTenantDatabaseManager`, `TenantScope` (enter/leave with a guaranteed `finally`). `TenantIterator` (round-robin over `TenantDatabaseManager::tenants()`) is in `Application\Dispatch` since P4 (I-32). Hosts implement the contracts for real tenancy.

### 10. Dispatcher (`Application\Dispatch\`)
`OutboxWorker` (and `Application\Inbox\InboxWorker`): the long-running loop with adaptive sleep, wake-up listening, stop conditions, signals, the recovery cadence, tenant iteration and memory checks. `LeaseRecovery`, `RecoveryRunner`, `WorkerIdentity`, `WorkerOptions`, `StopSignal`. It does not know about HTTP. It hands each leased item to the pipeline or processor runner.

### 11. Delivery Pipeline (`Application\Pipeline\`)
`DeliveryPipeline` runs the fixed stages for one leased delivery: `LoadDeliveryContext` → `EndpointGate` → `CircuitGate` → `BeginAttempt` → `BuildRequest` (serializer) → `Sign` → `ResolveDestination` (DestinationGuard) → `Send` (TransportDriver) → `Classify` → `Complete` (T4). `Complete` hands over to `AttemptCompletion`, whose transaction publishes the events after it commits; metrics that mirror an event are counted then. Each stage is a small class The stage order is fixed (`PipelineStageOrderTest`) and is not a user-configurable middleware chain (DX simplicity; ADR-013).

### 12. HTTP Transport (`Infrastructure\Http\`)
`HttpTransportDriver` (Guzzle client with `allow_redirects=false`, `verify=true`, explicit `proxy` setting, timeouts, a streamed response read capped at `max_response_bytes`, and `CURLOPT_RESOLVE` pinning from `SsrfGuard`), `ResponseBuffer`. The rules that need no I/O are in `Domain\Transport\`: `ResponseClassifier` (status → FailureClass/FailureCode), `RetryAfterParser` (delta-seconds and HTTP-date), `FailureCode` (enum).

### 13. Retry
Domain: `RetryDecision`, `RetryContext`. `Application\Retry\`: `ExponentialJitterRetryPolicy` (full jitter), `BoundedRetryPolicy` (holds any policy to the attempt limit and the failure class), `FixedDelayRetryPolicy` (an interim P4 policy kept for tests only).

### 14. Circuit Breaker
Domain: `CircuitState`, `CircuitTransitions` (pure functions: state + event → new state, cooldown). Infrastructure: `DbCircuitBreaker` (implements `CircuitBreaker`: probe acquisition through a conditional update, success and failure recording inside T4) and `NoopCircuitBreaker` (used when the breaker is off).

### 15. Security
Domain: `IpRangePolicy`, `UrlPolicy`, `Redactor`, `RedactionRules`. Infrastructure: `HmacSha256Signer` (implements `SignatureSigner`), `StandardWebhooksVerifier` (implements `InboundSignatureVerifier`), `SsrfGuard` (DNS resolution, IP classification, pin), `SystemDnsResolver` (implements `DnsResolver`), `LaravelSecretCipher` (implements `SecretCipher`), `SecretGenerator`, `ConfigInboundSecretProvider`.

### 16. Serialization (`Infrastructure\Serialization\`)
`JsonMessageSerializer` (implements `MessageSerializer`): canonical payload encoding and envelope construction. Inbound JSON is checked by `InboxIngestor`.

### 17. Events (`Events\`)
Immutable event DTOs (see [event-contracts](../api/event-contracts.md)). Each one carries ids, `tenantId`, `correlationId` and timestamps, and never payloads or secrets. It is dispatched through `EventPublisher` → the Laravel dispatcher, after commit only.

### 18. Console (`Laravel\Console\`)
The command classes listed in [artisan-commands](../api/artisan-commands.md). They are thin. Each parses options into a DTO and calls an application service.

### 19. Observability
`MetricsRecorder` contract (counter, gauge, histogram) with `NullMetricsRecorder` and `LogMetricsRecorder`. `BacklogCollector` (periodic DB counts), `StructuredLogger` (a PSR-3 wrapper adding the standard context), `HealthChecker` + checks, `EventMetrics` and `MeteredEventPublisher` (metrics from events), `GuardedMetrics` (enforces the catalog). `StatusReporter` (`Application\Status\`) is behind `outbox:status`, and `Pruner` (`Application\Retention\`) and `InboxPruner` behind the prune commands.

### 20. Testing (`Testing\`)
`MessagingFake` (`Messaging::fake()`: records messages in memory; assertions `assertRecorded`, `assertNotRecorded`, `assertRecordedTimes`), `FakeTransport` (scripted responses), `InboxRequestFactory` (builds correctly signed requests for host tests), `FrozenClock`. See [test-utilities](../testing/test-utilities.md).

### 21. Laravel Integration (`Laravel\`)
`ReliableMessagingServiceProvider` (config merge and publish, migration publish, bindings by tenancy mode and driver, command registration, optional inbox route), the `Facades\Messaging` facade, `MessagingManager` (the facade root), `Http\InboxController`, `Http\Middleware\LimitInboxBody`, `Http\Middleware\CorrelationMiddleware`, `ConfigValidator`, `LaravelEventPublisher`. The wake-up notifiers are `Infrastructure\Redis\RedisWakeupNotifier` and `Infrastructure\Wakeup\NullWakeupNotifier`.
