# P8: Inbox Processing Engine

## 1. Objective
Receive external webhooks reliably: verify them, store them durably before acknowledging, deduplicate them, and process them with host processors so that database effects commit exactly once together with the processed mark.

## 2. Scope
`InboxController` + the optional route registration; `LimitInboxBody` middleware (streamed size check); `SourceDefinition` + config parsing and validation; `InboundRequest` value object; tenant resolution through `TenantContextResolver::forInboundRequest`; verification (P7 verifier); idempotency key and event-type extraction; `DbInboxRepository` (ingest upsert, claim target, begin-attempt, T8 lock check, T9 failure, recovery); `InboxWorkerLoop` (reusing P4's claim strategies with `ClaimTarget::inbox()`); `ProcessorRegistry`; `ProcessingContext`; the processing transaction (T8) including a transaction-leak check; `UnhandledEventPolicy`; inbox DLQ in `DeadLetterManager`; commands `inbox:work`, `inbox:retry-dead-letters`, `inbox:discard-dead-letters`, `inbox:prune`; the inbox events; `InboxRequestFactory` (testing utility, needed by the tests here).

## 3. Explicit non-scope
Provider-specific verifiers (documentation examples only, P12); a dashboard.

## 4. Prerequisites
P4, P6, P7 (P7a verifier at minimum, plus the P7b redactor).

## 5. Architectural decisions applied
ADR-011, ADR-002, ADR-019 (ACR-002 ordering), ADR-015 (inbox retention).

## 6. Required components
As in Scope.

## 7. Required contracts
`InboxProcessor`, `InboundSignatureVerifier`, `InboundSecretProvider`, `TenantContextResolver::forInboundRequest`.

## 8. Database changes
None.

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `src/Laravel/Http/InboxController.php`, `Middleware/LimitInboxBody.php` | HTTP edge |
| `src/Application/Inbox/{InboxIngestor,InboxProcessorRunner,InboxWorkerLoop}.php` | Use cases |
| `src/Domain/Inbox/*` | Sources, statuses, strategies, context |
| `src/Infrastructure/Database/Repositories/DbInboxRepository.php` | SQL |
| `src/Laravel/Console/Inbox*Command.php` | Commands |

## 10. Implementation tasks
1. Request pipeline in the order of [inbox-api](../api/inbox-api.md#incoming-webhook-lifecycle): size → content type and JSON → source → tenant (routing only) → verify → key and event type → T7 → 202. Respond only after commit.
2. The ingest upsert per engine, plus duplicate detection, `duplicate_count`, and the payload-mismatch warning.
3. Inbox claim, begin-attempt, and recovery through the P4 strategies with the inbox `ClaimTarget`.
4. T8: TransactionRunner → `SELECT … FOR UPDATE` with the lease guard → resolve the processor (fresh instance) → run with `ProcessingContext` and `Messaging::withContext(causation = inbox id)` → mark processed and insert the attempt → commit. After the callback, assert `transactionLevel()` equals the runner's level (no leaks).
5. T9 failure handling with the classifier (`PermanentProcessingFailure`, deadlock codes, others), the retry policy, and dead-lettering.
6. Unhandled policy, skip and dead-letter.
7. Commands and DLQ integration. Prune with the retention warning.
8. Extend the `CanarySecretTest` to inbound.

## 11. Unit tests
`SourceDefinitionValidationTest`, `IdempotencyKeyDerivationTest`, `EventTypeExtractionTest`, `ProcessorRegistryTest`, `ProcessorOutcomeClassifierTest`, `InboundRequestFactoryTest`.

## 12. Integration tests
`InboxIngestTest` (every response code in the table), `InboxBodyLimitTest` (zero DB queries on 413), `InboxDedupTest`, `InboxDuplicatePayloadMismatchTest`, `InboxProcessingTransactionTest`, `InboxStaleLeaseTest`, `InboxUnhandledPolicyTest`, `InboxLiveSlowProcessorTest`, `ProcessorOutboxChainingTest`, `InboxPruneTest`, `InboundTenantSpoofTest`, `InboxDbUnavailable503Test`.

## 13. Failure tests
`InboxCrashTest` (FI-6), FI-7, `InboxDedupConcurrencyTest` (50 processes), `TransactionLeakTest`, deadlock in a processor gives a retry.

## 14. Security considerations
Nothing unverified is persisted. Response bodies are generic. Headers are allowlisted and redacted. The body is never logged. Tenants come only from routing data. Recommend rate-limiting middleware.

## 15. Dependencies on other phases
P4, P6, P7. It blocks P10.

## 16. Deliverables
A complete inbox with tests and commands.

## 17. Acceptance criteria
- 202 is returned only after commit (verified with a failpoint between commit and response).
- Effective-once database effects under kill -9 (FI-6).
- 50-way concurrent duplicates give one row.
- No processor call happens without a valid lease.

## 18. Definition of Done
Green matrix, report, approval.

## 19. Known risks
- A processor that opens its own outer transaction on the same connection breaks the T8 guarantee. It is detected by the leak check and documented.
- Long-running processors hold row locks on inbox rows. That is acceptable (the rows are private to the worker), but it can affect host tables. Document processor design guidance.

## 20. AI-agent execution instructions
Reuse the P4 claiming and recovery code through `ClaimTarget`. Do not duplicate SQL. Never read the request body before verification except to measure its size. Treat the response status table as a contract and test every row.
