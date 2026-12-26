# Contracts

These are the public contracts (semver-stable from 1.0) and the internal contracts (marked `@internal`, which may change in minor releases). Signatures are PHP 8.3. Every contract file declares `strict_types=1`. Value objects referenced here are `final readonly` classes in `Domain\*`.

Each contract below was checked against the interface admission rule ([dependency-rules](../architecture/dependency-rules.md#interface-admission-rule)): (a) ≥ 2 implementations, (b) host-provided, or (c) isolates an external effect.

---

## OutboxableEvent (public, host-implemented, rule b)

```php
interface OutboxableEvent
{
    /** Lowercase dotted type, e.g. "order.placed". Must match ^[a-z0-9]+(?:[._-][a-z0-9]+)*$, ≤150 chars. */
    public function eventType(): string;
    /** ≥ 1. Increment on breaking payload changes (ADR-017). */
    public function schemaVersion(): int;
    public function aggregateType(): string;          // ≤100 chars, non-empty
    public function aggregateId(): string;            // ≤191 chars, non-empty
    /** @return array<string, mixed> JSON-serializable; no objects except JsonSerializable; no resources/closures. */
    public function payload(): array;
    /** Stable key for deduplicating the SAME fact, or null. ≤191 chars. */
    public function idempotencyKey(): ?string;
    /** When the fact occurred; null → recording time. */
    public function occurredAt(): ?\DateTimeImmutable;
}
```
Errors: invalid values raise `InvalidOutboxableEvent` (with the field name) from the recorder. The contract itself never throws by design. An optional trait `RecordsAsOutboxEvent` supplies defaults: `schemaVersion() = 1`, `idempotencyKey() = null`, `occurredAt() = null`.

## OutboxRecorder (public, rule a: `DbOutboxRecorder`, `Testing\FakeOutboxRecorder`)

```php
interface OutboxRecorder
{
    /**
     * Persist the message and its planned deliveries on the resolved connection inside its CURRENT transaction.
     * @throws OutboxTransactionRequired  no open transaction on the resolved connection
     * @throws TenantContextMissing        tenancy mode requires a tenant and none resolved
     * @throws InvalidOutboxableEvent      validation failure (event type, lengths, schema version)
     * @throws PayloadTooLarge             serialized payload > outbox.max_payload_bytes
     * @throws IdempotencyConflict         same idempotency key recorded earlier with a different payload_hash
     * @throws \Illuminate\Database\QueryException  database errors propagate unchanged (host transaction decides)
     */
    public function record(OutboxableEvent $event, ?RecordOptions $options = null): RecordedMessage;
}
```
`RecordOptions`: `forTenant(TenantContext)`, `onConnection(string)`, `withCorrelationId(string)`, `withCausationId(string)`, `withMetadata(array)`.
`RecordedMessage`: `messageId`, `tenantId`, `duplicate: bool`, `deliveryCount: int`, `status`.

## MessageRepository (internal, rule c: isolates SQL, fakeable)

```php
interface MessageRepository extends TenantAwareRepository
{
    /** Idempotent insert. Returns the stored identity, which differs from $draft->id when duplicate. */
    public function insert(TenantContext $t, MessageDraft $draft, int $deliveryCount): StoredMessageRef;
    public function find(TenantContext $t, MessageId $id): ?MessageRecord;
    /** Locks the row (FOR UPDATE) and recomputes status from deliveries; must run inside a TransactionRunner transaction.
     *  Settlement says the status, whether it changed, how many deliveries are dead, and the correlation id. */
    public function settle(TenantContext $t, MessageId $id): Settlement;
    /** @return list<UnsettledMessage> Pending messages with no non-terminal deliveries (settle sweep). Locks them, skipping locked ones. */
    public function findUnsettled(TenantContext $t, int $limit, int $minAgeSeconds, ?array $tenants = null, array $excludeTenants = []): array;
    /** Deletes up to $chunk finished messages, their deliveries and attempts, children first. Inside a transaction.
     *  $t chooses the connection; $tenants the rows (null = all). */
    public function pruneCompleted(TenantContext $t, \DateTimeImmutable $before, int $chunk, ?array $tenants = null): PruneCounts;
    /** The same for dead-lettered messages; one with a pending or in-flight delivery is left alone. */
    public function pruneDeadLettered(TenantContext $t, \DateTimeImmutable $before, int $chunk, ?array $tenants = null): PruneCounts;
    /** For a dry run. */
    public function countPrunable(TenantContext $t, \DateTimeImmutable $completedBefore, ?\DateTimeImmutable $deadBefore = null, ?array $tenants = null): int;
}
```

## DeliveryRepository (internal)

```php
interface DeliveryRepository extends TenantAwareRepository
{
    /** @param list<PlannedDelivery> $plan */
    public function insertPlanned(TenantContext $t, MessageId $message, array $plan): void;
    /** Conditional; returns new attempt number, or null if lease lost. Autocommit (T3). */
    public function beginAttempt(TenantContext $t, DeliveryId $id, LeaseToken $lease, int $leaseSeconds): ?int;
    /** T4 core: conditional status update. Returns false if lease lost (caller must not write anything else). */
    public function complete(TenantContext $t, CompletionCommand $cmd): bool;
    /** T5: release (no defer) or defer until; never consumes attempts. */
    public function release(TenantContext $t, DeliveryId $id, LeaseToken $lease, ?int $deferSeconds = null, ?DeferReason $reason = null, ?int $maxDeferralSeconds = null): bool;
    /** Dead-letters a delivery this lease holds that has been put off for too long, before its attempt begins (OD-04). */
    public function expireDeferred(TenantContext $t, DeliveryId $id, LeaseToken $lease, int $maxDeferralSeconds, FailureClass $class, string $failureCode): bool;
    /** Cancels a delivery this lease holds, before its attempt begins (archived endpoint). */
    public function cancelLeased(TenantContext $t, DeliveryId $id, LeaseToken $lease, string $failureCode): bool;
    /** Cancels pending deliveries only. @return list<CancelledDelivery> */
    public function cancelPendingForEndpoint(TenantContext $t, EndpointId $endpoint): array;
    /** Oldest first, keyset pagination on (dead_lettered_at, id). @return list<DeadLetterView> */
    public function findDeadLetters(TenantContext $t, DeadLetterFilter $f, int $limit, ?DeadLetterCursor $after = null): array;
    /** Locks those still dead-lettered, in id order (T10). @return list<DeadDelivery> */
    public function lockDeadLetters(TenantContext $t, array $ids): array;
    /** dead_lettered → pending with max_attempts = attempt_count + budget. Never resets attempt_count. */
    public function replay(TenantContext $t, DeliveryId $id, int $attemptBudget, int $delaySeconds): bool;
    /** dead_lettered → cancelled. */
    public function discard(TenantContext $t, DeliveryId $id): bool;
    /** For --all-tenants in shared mode. @return list<string> */
    public function tenantsWithDeadLetters(TenantContext $scope): array;
}
```
Every conditional method returns `bool` or `?int`. "Not matched" is a normal outcome, not an exception. Database failures throw `QueryException`.

## MessageClaimStrategy (internal, rule a: PostgreSQL and MySQL)

```php
interface MessageClaimStrategy
{
    /** T2. Returns leased rows; empty list when nothing eligible. Never blocks on locked rows. */
    public function claim(TenantContext $t, ClaimTarget $target, ClaimRequest $request): ClaimBatch;
    /** T6 selection: rows with expired leases, locked with SKIP LOCKED, inside the caller's transaction. */
    public function lockExpired(TenantContext $t, ClaimTarget $target, int $limit, ?array $tenants = null, array $excludeTenants = []): array;
    /** T2 for the inbox. The same rules as claim(). */
    public function claimInbox(TenantContext $t, ClaimRequest $request): InboxClaimBatch;
    /** T6 selection for the inbox. The same rules as lockExpired(). */
    public function lockExpiredInbox(TenantContext $t, int $limit, ?array $tenants = null, array $excludeTenants = []): array;
}

interface ClaimStrategyFactory
{
    /** @throws UnsupportedDatabase */
    public function for(TenantContext $t): MessageClaimStrategy;
}
```
`ClaimRequest`: `batchSize` (1..500), `leaseSeconds`, `workerId`, `?list<string> tenants` (shared-mode pinning), `list<string> excludeTenants`, `?list<string> sources` (inbox only; null = every source).
`ClaimBatch`: `lease`, `list<LeasedDelivery>`.
Errors: `UnsupportedDatabase` from the factory when no strategy supports the detected capabilities. **There is no fallback strategy.**

## TransportDriver (public, rule a/c: `HttpTransportDriver`, `FakeTransport`)

See [transport-contracts](transport-contracts.md). It never throws for delivery outcomes and returns `TransportResult`. It throws only `TransportMisconfigured` (a programming or configuration error).

## MessageSerializer (internal, rule c)

```php
interface MessageSerializer
{
    /** Canonical JSON (JSON_THROW_ON_ERROR|UNESCAPED_SLASHES|UNESCAPED_UNICODE|PRESERVE_ZERO_FRACTION), depth ≤ 64. $field names the value in the error.
     *  @throws InvalidOutboxableEvent (not an object, too deep, not encodable) */
    public function serializePayload(array $payload, string $field = 'payload'): string;
    /** Deterministic envelope bytes from stored data; identical across retries. */
    public function envelope(MessageRecord $message): string;
}
```
Inbound bodies do not go through this contract: `InboxIngestor` checks that a body is a JSON object in UTF-8, after its signature was verified (I-67).

## RetryPolicy (public, rule a: exponential jitter, fixed for tests; hosts may supply)

```php
interface RetryPolicy
{
    /** Pure: no I/O. Must be deterministic given RandomSource. */
    public function decide(RetryContext $ctx): RetryDecision;
}
```
`RetryContext`: `attemptNumber` (≥1, the attempt that just failed), `maxAttempts`, `failureClass`, `?retryAfterSeconds`, `direction` (`outbound`/`inbound`).
`RetryDecision`: `retry(int delaySeconds)` | `deadLetter(string reasonCode)`. Contract rule: implementations **must** return `deadLetter` when `attemptNumber >= maxAttempts` or `failureClass !== transient`. The pipeline enforces this as well, so a host policy cannot cause unbounded retries.

## CircuitBreaker (internal, rule c)

```php
interface CircuitBreaker
{
    /** Conditional-update based; never blocks. */
    public function acquire(TenantContext $t, EndpointId $endpoint): CircuitDecision; // allow() | probe(string token) | defer(int seconds, DeferReason)
    /** Called INSIDE T4 (after delivery update, before settle) per global lock order. Returns the change, if any, for the caller to raise as an event after commit. */
    public function recordOutcome(TenantContext $t, EndpointId $endpoint, CircuitDecision $decision, AttemptOutcome $outcome, ?string $failureCode = null): ?CircuitChange;
}
```
Errors: database errors propagate. If the breaker row is missing, `acquire` upserts it and returns `Allow`. `NoopCircuitBreaker` always allows and is used when `circuit_breaker.enabled` is false. See consistency-review I-71 for why the failure code and `CircuitChange` were added.

## SignatureSigner (public, rule c; one implementation in v1 but host-replaceable for alternate schemes)

```php
interface SignatureSigner
{
    /** @param non-empty-list<SigningSecret> $secrets current first, then non-expired previous */
    public function sign(string $messageId, int $timestamp, string $body, array $secrets): SignatureHeaders;
    public function scheme(): string; // "standard_webhooks_v1"
}
```
Errors: `InvalidSecret` for an undecodable secret, which the pipeline classifies as `configuration` (`secret_decrypt_failed`) and sends nothing.

## InboundSignatureVerifier (public, rule b/a)

```php
interface InboundSignatureVerifier
{
    /** Must use constant-time comparison; must check timestamp tolerance; must not throw on bad input. */
    public function verify(InboundRequest $request, SourceDefinition $source, InboundSecrets $secrets): VerificationResult;
    public function method(): string; // stored in inbox_messages.verification_method
}
```
`VerificationResult`: `verified(?string externalId, ?\DateTimeImmutable signedAt)` | `rejected(RejectionReason)`. The reasons are `missing_headers`, `bad_signature`, `timestamp_out_of_tolerance`, `malformed`. The reason is logged and **never** returned to the sender beyond a generic 401.

## TenantContextResolver (public, rule b)

```php
interface TenantContextResolver
{
    /** @throws TenantContextMissing when tenancy is required and none is active */
    public function current(): TenantContext;
    /** Routing data only (route params, host). Return null for unknown tenant → 404. Must not read the body. */
    public function forInboundRequest(InboundRequest $request, SourceDefinition $source): ?TenantContext;
}
```
`InboundRequest` is a Domain value object built by `InboxController` from the Laravel request. It holds `host`, `path`, `routeParameters`, `headers` (lowercased names) and `body`. Using it keeps `Contracts\` free of `Illuminate\*`, as [dependency-rules](../architecture/dependency-rules.md) requires. Implementations must not read `body`. A PHPStan rule cannot enforce that, so it is a documented contract obligation, and `InboundTenantSpoofTest` checks it for the default resolvers.

## TenantConnectionResolver (public, rule b)

```php
interface TenantConnectionResolver
{
    /** @throws UnknownTenant */
    public function connectionFor(string $tenantId): string;
}
```

## TenantDatabaseManager (public, rule b)

```php
interface TenantDatabaseManager
{
    /** @return iterable<string> tenant ids to serve; only fully-migrated tenants. */
    public function tenants(): iterable;
    public function activate(TenantContext $tenant): void;
    public function deactivate(TenantContext $tenant): void;   // must be idempotent; must not throw for already-inactive
    public function migrate(TenantContext $tenant): void;
    /** Optional identity check (connection-management); return null to skip. */
    public function expectedDatabaseName(TenantContext $tenant): ?string;
}
```

## TenantAwareRepository (internal marker)

```php
/** Every public method's FIRST parameter MUST be TenantContext. Enforced by a PHPStan rule (P1). */
interface TenantAwareRepository {}
```

## InboxProcessor (public, rule b)

```php
interface InboxProcessor
{
    /**
     * Apply business effects for one inbox message.
     * Runs INSIDE a transaction on $context->connectionName(); use that connection for every write.
     * Return normally = success (committed together with status=processed).
     * Throw PermanentProcessingFailure = dead-letter now (transaction rolled back).
     * Throw anything else = transient (rolled back, retried per RetryPolicy).
     * Do NOT commit, rollback or open a new transaction on that connection; nested savepoints via
     * DB::transaction() are permitted. External side effects should be recorded via Messaging::record().
     */
    public function process(InboxMessage $message, ProcessingContext $context): void;
}
```

---

## Internal contracts (rule c)

| Contract | Purpose | Implementations |
|---|---|---|
| `TransactionRunner` | Run LRM-owned transactions (isolation, timeouts, buffer events until commit) | `DbTransactionRunner` |
| `EventPublisher` | Dispatch lifecycle events after commit | `LaravelEventPublisher`, `RecordingEventPublisher` (tests) |
| `TransactionGuard` | Roll back and report a transaction that host code left open on LRM's connection | `DbTransactionGuard` |
| `HostTransaction` | See whether the host has a transaction open, and run a callback after it commits | `DbHostTransaction` |
| `DeliveryPlanner` | Decide where a message goes | `DbDeliveryPlanner` |
| `EndpointRepository` | Store endpoints, read their subscriptions and encrypted signing secret | `DbEndpointRepository` |
| `AuditLog` | Append operator actions in the caller's transaction | `DbAuditLog` |
| `SecretGenerator` | Create new signing secrets | `Infrastructure\Security\SecretGenerator` |
| `InboxRepository` | Store inbound messages, their processing state and attempts, and replay, discard and prune them | `DbInboxRepository` |
| `StatusReader` | The bounded counts behind `outbox:status` and the backlog gauges | `DbStatusReader` |
| `DeadlockDetector` | Whether an exception is a deadlock or serialization failure | `DbDeadlockDetector` |
| `AttemptRepository` | Add to and read the attempt history | `DbAttemptRepository` |
| `WorkerDatabase` | Check, configure, reconnect and close a worker's database session | `DbWorkerDatabase` |
| `Tenancy\TenantActivation` | Run work with a tenant active | `TenantScope` |
| `WakeupNotifier` | Best-effort worker wake-up: `notify()` after a commit, `wait()` while idle | `NullWakeupNotifier`, `RedisWakeupNotifier` |
| `MetricsRecorder` | Counters, gauges, histograms. LRM talks to it through `GuardedMetrics`, which enforces the [catalog](../observability/metrics.md) and catches exceptions | `NullMetricsRecorder`, `LogMetricsRecorder`, host adapters |
| `HealthCheck` (internal) | One health check: `id()`, `run(HealthTarget): CheckResult` (finding I-78) | the classes of `Application\Observability\Health` |
| `HealthProbe` (internal) | The read-only, bounded queries the checks need | `DbHealthProbe` |
| `RedisPing` (internal) | Whether Redis answers | `RedisPingProbe` |
| `SecretCipher` | Encrypt and decrypt endpoint secrets | `LaravelSecretCipher` |
| `DnsResolver` | Resolve A/AAAA records. An empty list means the name does not exist; `DnsResolutionFailed` means no answer. | `SystemDnsResolver`, `StaticDnsResolver` (tests) |
| `DestinationGuard` | Decide, before each attempt, whether a URL may be called and at which addresses | `SsrfGuard` |
| `Clock` (in `Domain\Shared`) | In-process monotonic and wall time for durations | `SystemClock`, `Testing\FrozenClock` |
| `IdGenerator` (in `Domain\Shared`) | UUIDv7 / UUIDv4 | `RamseyIdGenerator` |
| `RandomSource` | Jitter | `SecureRandomSource`, `SeededRandomSource` |
| `InboundSecretProvider` | Secrets for a source and a tenant: `secretsFor(SourceDefinition, TenantContext): InboundSecrets` | `ConfigInboundSecretProvider` (hosts may bind their own for per-tenant secrets) |

## Exception hierarchy

```
MessagingException (abstract, extends \RuntimeException)
├── DnsResolutionFailed               (a DNS lookup got no answer)
├── ConfigurationException
│   ├── InvalidConfiguration          (boot-time validation)
│   ├── InvalidEndpointConfiguration
│   ├── UnsupportedDatabase           (capability check failed — no fallback)
│   └── TransportMisconfigured
├── RecordingException
│   ├── OutboxTransactionRequired
│   ├── InvalidOutboxableEvent
│   ├── PayloadTooLarge
│   └── IdempotencyConflict
├── TenancyException
│   ├── TenantContextMissing
│   ├── UnknownTenant
│   ├── TenantConnectionMismatch
│   └── TenantIsolationViolation
├── SecurityException
│   ├── InvalidSecret
│   └── SecretDecryptionFailed
└── InboxException
    ├── PermanentProcessingFailure    (thrown by host processors)
    ├── InvalidPayload                (a stored payload that cannot be read)
    └── ProcessorBrokeTransaction     (a processor left the transaction it was given open, or closed it)
```
Exceptions never include secrets, signatures or payload contents in messages. They include ids only.
