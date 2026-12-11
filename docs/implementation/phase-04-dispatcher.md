# P4: Distributed Dispatcher and Concurrency

## 1. Objective
Implement safe distributed claiming, lease ownership, attempt accounting and recovery for outbox deliveries, and the long-running `outbox:work` loop. Every concurrency invariant C1–C5 is proven with real processes on both engines. In this phase the transport is a `FakeTransport`.

## 2. Scope
`MessageClaimStrategy` + `PostgresSkipLockedClaimStrategy` + `MySqlSkipLockedClaimStrategy` + `ClaimStrategyFactory`; `ClaimTarget` (deliveries; the inbox target is defined but used in P8); `DeliveryRepository::beginAttempt/complete/release`; settle; `LeaseRecovery` (unstarted release, abandoned attempt, settle sweep); `RetryPolicy` contract + `FixedDelayRetryPolicy` (interim); `OutboxWorker` loop (adaptive sleep, stop conditions, signals, recovery cadence, tenant iteration in separate mode, shared-mode per-row TenantScope, `--tenant`/`--exclude-tenant`/`--tenant-shard`); `WorkerIdentity`; a minimal `DeliveryPipeline` skeleton with the stages LoadContext → EndpointGate → BeginAttempt → Send(FakeTransport) → Complete; `RedisWakeupNotifier` + worker wake listening; commands `outbox:work` and `outbox:recover-expired`; the events `DeliveryLeaseExpired`, `StaleLeaseResultDiscarded`, `WorkerStarted`, `WorkerStopping`, `TenantSkipped`.

## 3. Explicit non-scope
Real HTTP, signing, classification beyond success or failure from the fake (P5); exponential policy (P6); circuit (P9).

## 4. Prerequisites
P3.

## 5. Architectural decisions applied
ADR-004, ADR-005, ADR-014, ADR-016.

## 6. Required components
Claim strategies, lease recovery, worker loop, commands, wake-up.

## 7. Required contracts
`MessageClaimStrategy`, `RetryPolicy`, `TransportDriver` (interface only, plus `FakeTransport`), `WakeupNotifier` (Redis implementation).

## 8. Database changes
None.

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `src/Infrastructure/Database/Claiming/*` | Engine-specific claim and expired-lock SQL |
| `src/Application/Dispatch/OutboxWorker.php` | The loop |
| `src/Application/Dispatch/LeaseRecovery.php` | Recovery procedure ([recovery-architecture](../architecture/recovery-architecture.md)) |
| `src/Application/Pipeline/DeliveryPipeline.php` + `Stages/*` | Skeleton stages |
| `src/Laravel/Console/{OutboxWorkCommand,RecoverExpiredCommand}.php` | Commands |
| `src/Infrastructure/Redis/RedisWakeupNotifier.php` | `LPUSH lrm:wake:{tenant}` with expiry; the worker does `BLPOP` with a timeout = current sleep |
| `tests/Support/worker.php` | Concurrency harness |

## 10. Implementation tasks
1. Claim SQL per [postgresql-strategy](../database/postgresql-strategy.md#claim-deliveries) / [mysql-strategy](../database/mysql-strategy.md#claim). `EXPLAIN` tests.
2. Begin-attempt, complete, release and defer, all conditional, all setting `updated_at`.
3. The T4 transaction with the lock order (delivery → attempt insert → [breaker placeholder] → settle).
4. Recovery with SKIP LOCKED, abandoned attempt rows, RetryPolicy decision, settle, and the sweep.
5. Worker loop: options per [artisan-commands](../api/artisan-commands.md#outboxwork-p4); `pcntl_async_signals(true)` when available; release of unstarted items on stop; memory, time and job limits; DB reconnect with backoff; `max_consecutive_internal_errors`; the internal-error path ([failure-handling](../reliability/failure-handling.md) rule 5).
6. Separate mode: TenantIterator, per-tenant recovery cadence, `TenantSkipped` on missing tables.
7. Redis wake-up: optional, failure-tolerant (a Redis error logs WARNING once per minute and falls back to polling).
8. The concurrency harness and the C1–C5 tests.

## 11. Unit tests
`WorkerOptionsTest`, `AdaptiveSleepTest`, `StopConditionsTest`, `RecoveryDecisionTest` (with a fake RetryPolicy), `PipelineStageOrderTest`.

## 12. Integration tests
`ClaimTest`, `ClaimExplainTest`, `ClaimTenantFilterTest`, `BeginAttemptTest`, `ReleaseTest`, `CompleteTest`, `RecoveryUnstartedTest`, `RecoveryAbandonedTest`, `SettleTest`, `SettleSweepTest`, `WorkerSignalTest`, `SeparateDbWorkerTest`, `RedisWakeupTest` (optional service in CI), `RedisDownFallbackTest`, `UnsupportedDatabaseExitCodeTest` (exit 3).

## 13. Failure tests
The concurrency catalog: `ClaimExclusivityTest`, `NoBlockingTest`, `StaleWorkerTest` (+ mutation), `AbandonedAttemptTest` (kill -9), `SettleRaceTest`, `RecoveryVsCompletionTest`, `GracefulShutdownTest`. Failpoints FI-1, FI-3 and FI-4 in short form.

## 14. Security considerations
Lease tokens are never logged in full. Recovery never touches rows from other tenants beyond the query's scope (shared mode recovers globally by design; separate mode per tenant connection).

## 15. Dependencies on other phases
P3. It blocks P5 and P8.

## 16. Deliverables
Workers that reliably move deliveries to terminal states using a fake transport, plus a proven concurrency model.

## 17. Acceptance criteria
- C1–C5 are proven on both engines, including mutation checks for C1 and C3.
- `EXPLAIN` shows the claim index is used on both engines.
- No network or transport call happens inside an open transaction (spy test).
- Graceful shutdown consumes no attempts for unstarted items.

## 18. Definition of Done
Green matrix including the concurrency suite. Report. Approval.

## 19. Known risks
- PHP signal handling differs without `pcntl`. Document that `--max-time` is required for rolling restarts then.
- MySQL `IN (…)` lists with large batches: the batch is capped at 500.
- CI flakiness in process tests. Follow the flakiness policy.

## 20. AI-agent execution instructions
Implement the SQL exactly as written in the strategy documents. If an engine requires a deviation, document it there first. Never "optimize" by merging T3 into T2 (that would consume attempts on deferral) or T4 across items. Prove each invariant with a test before moving on.
