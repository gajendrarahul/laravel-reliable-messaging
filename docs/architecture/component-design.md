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
| 13 | Retry | `Domain\Retry\` | Domain | P4 (contract and interim) / P6 (policy) |
| 14 | Circuit Breaker | `Domain\CircuitBreaker\` (state machine) + `Infrastructure\Database\CircuitBreaker\` | Domain + Infrastructure | P9 |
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
Value objects and primitives: `MessageId`, `DeliveryId`, `InboxMessageId`, `EndpointId`, `LeaseToken`, `WorkerId`, `CorrelationId`, `CausationId`, `EventType` (validates the pattern), `FailureClass` (enum), `FailureCode` (enum), `Clock` (interface, used only for in-process time such as durations; DB time is used for state), `IdGenerator` (interface; the default implementation uses ramsey/uuid v7), `RandomSource` (interface, for jitter), `Duration`, the `MessagingException` hierarchy. It has no Laravel, PDO, Guzzle or Redis imports.

### 3. Messages (`Domain\Message\`)
`MessageDraft` (what the recorder builds from an `OutboxableEvent` plus `MessageContext`), `MessageRecord` (a stored row read model), `MessageStatus` (enum), `MessageSettlement` (a pure function: list of delivery statuses → message status), `MessageContext` (correlation and causation, immutable, propagated through `MessageContextStack`), `PayloadPolicy` (size limit, JSON depth ≤ 64).

### 4. Deliveries (`Domain\Delivery\`)
`DeliveryStatus` (enum), `PlannedDelivery`, `DeliveryRecord`, `Lease` (token, expiry, worker), `SubscriptionMatcher` (exact, prefix `x.*`, `*`), `DeliveryPlan` (deterministic: endpoints sorted by id, one delivery each), `AttemptOutcome` (enum), `CompletionCommand` (the data T4 needs), `DeferReason` (enum: `circuit_open`, `probe_in_progress`, `endpoint_disabled`).

### 5. Inbox (`Domain\Inbox\`)
`InboxStatus`, `SourceDefinition` (name, verifier, idempotency strategy, tenant strategy, event-type extractor, max attempts), `IdempotencyStrategy` (enum: `header`, `payload_path`, `body_hash`), `InboxMessage` (read model handed to processors), `ProcessingContext`, `PermanentProcessingFailure` (exception), `UnhandledEventPolicy` (enum: `dead_letter`, `skip`).

### 6. Database (`Infrastructure\Database\`)
`SqlDialect` interface with `PostgresDialect` and `MySqlDialect` (db-now expression, interval arithmetic, upsert syntax, isolation statement, lock timeout statement); `DatabaseCapabilities` + `PostgresCapabilities` + `MySqlCapabilities` (the startup checks in the strategy docs); `TransactionRunner` (runs LRM-owned transactions: isolation, `SET LOCAL` timeouts, the after-commit event buffer); migrations (published stubs); `TableNames` (prefix support).

### 7. Repositories (`Infrastructure\Database\Repositories\`)
`DbMessageRepository`, `DbDeliveryRepository`, `DbEndpointRepository`, `DbAttemptRepository`, `DbInboxRepository`, `DbAuditLog`. They use the query builder and raw SQL through `SqlDialect`. **No Eloquent** (ADR-012). Every public method takes `TenantContext` as its first argument (the `TenantAwareRepository` rule). Every conditional update returns `bool` (affected = 1) or throws.

### 8. Database Claiming (`Infrastructure\Database\Claiming\`)
`PostgresSkipLockedClaimStrategy`, `MySqlSkipLockedClaimStrategy` (both implement `MessageClaimStrategy`), `ClaimTarget` (deliveries | inbox: table, status names, index name), `ClaimStrategyFactory` (picks by driver **after** the capability check passes, and throws `UnsupportedDatabase` otherwise; no fallback).

### 9. Tenancy
Domain: `TenantContext` (tenantId, connectionName), `TenancyMode` (enum `single`, `shared`, `separate`). Infrastructure: `SingleTenantResolver`, `ConfigTenantConnectionResolver`, `NullTenantDatabaseManager`, `TenantScope` (enter/leave with a guaranteed `finally`). `TenantIterator` (round-robin over `TenantDatabaseManager::tenants()`) is in `Application\Dispatch` since P4 (I-32). Hosts implement the contracts for real tenancy.

### 10. Dispatcher (`Application\Dispatch\`)
`OutboxWorker` and `InboxWorkerLoop`: the long-running loop with adaptive sleep, wake-up listening, stop conditions, signals, the recovery cadence, tenant iteration and memory checks. `WorkerIdentity`, `WorkerOptions`, `StopSignal`. It does not know about HTTP. It hands each leased item to the pipeline or processor runner.

### 11. Delivery Pipeline (`Application\Pipeline\`)
`DeliveryPipeline` runs the fixed stages for one leased delivery: `LoadDeliveryContext` → `EndpointGate` → `CircuitGate` → `BeginAttempt` → `BuildRequest` (serializer + signer) → `Send` (TransportDriver) → `Classify` → `Complete` (T4) → `Publish` (events and metrics). Each stage is a small class with unit tests. The stage order is fixed and is not a user-configurable middleware chain (DX simplicity; ADR-013).

### 12. HTTP Transport (`Infrastructure\Http\`)
`HttpTransportDriver` (Guzzle client with `allow_redirects=false`, `verify=true`, explicit `proxy` setting, timeouts, a streamed response read capped at `max_response_bytes`, and `CURLOPT_RESOLVE` pinning from `SsrfGuard`), `ResponseClassifier` (status → FailureClass/FailureCode), `RetryAfterParser` (delta-seconds and HTTP-date).

### 13. Retry (`Domain\Retry\`)
`ExponentialJitterRetryPolicy` (full jitter), `RetryDecision`, `RetryContext`, `FixedDelayRetryPolicy` (an interim P4 policy kept for tests only).

### 14. Circuit Breaker
Domain: `CircuitState`, `CircuitTransitions` (pure functions: state + event → new state, cooldown). Infrastructure: `DbCircuitBreaker` (implements `CircuitBreaker`: probe acquisition through a conditional update, success and failure recording inside T4).

### 15. Security
Domain: `IpRangePolicy`, `UrlPolicy`, `RedactionRules`. Infrastructure: `HmacSha256Signer` (implements `SignatureSigner`), `StandardWebhooksVerifier` (implements `InboundSignatureVerifier`), `SsrfGuard` (DNS resolution, IP classification, pin), `DnsResolver` interface + `SystemDnsResolver`, `LaravelSecretCipher` (implements `SecretCipher`), `SecretGenerator`, `Redactor`.

### 16. Serialization (`Infrastructure\Serialization\`)
`JsonMessageSerializer` (implements `MessageSerializer`): canonical payload encoding, envelope construction, inbound JSON decoding with depth and size limits.

### 17. Events (`Events\`)
Immutable event DTOs (see [event-contracts](../api/event-contracts.md)). Each one carries ids, `tenantId`, `correlationId` and timestamps, and never payloads or secrets. It is dispatched through `EventPublisher` → the Laravel dispatcher, after commit only.

### 18. Console (`Laravel\Console\`)
The command classes listed in [artisan-commands](../api/artisan-commands.md). They are thin. Each parses options into a DTO and calls an application service.

### 19. Observability
`MetricsRecorder` contract (counter, gauge, histogram) with `NullMetricsRecorder` and `LogMetricsRecorder`. `BacklogCollector` (periodic DB counts), `StructuredLogger` (a PSR-3 wrapper adding the standard context), `HealthChecker` + checks.

### 20. Testing (`Testing\`)
`MessagingFake` (`Messaging::fake()`: records messages in memory; assertions `assertRecorded`, `assertNotRecorded`, `assertRecordedTimes`), `FakeTransport` (scripted responses), `InboxRequestFactory` (builds correctly signed requests for host tests), `FrozenDbClock` helpers for test databases.

### 21. Laravel Integration (`Laravel\`)
`ReliableMessagingServiceProvider` (config merge and publish, migration publish, bindings by tenancy mode and driver, command registration, optional inbox route), the `Facades\Messaging` facade, `MessagingManager` (the facade root), `Http\InboxController`, `Http\Middleware\LimitInboxBody`, `ConfigValidator`, `LaravelEventPublisher`, `RedisWakeupNotifier` / `NullWakeupNotifier`.
