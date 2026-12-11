# P2: Transactional Outbox Core

## 1. Objective
Let a host persist an outbound message atomically with its business data on the same connection and transaction, with validation, idempotency, correlation and after-commit signalling. Planning comes in P3. In P2, every message is recorded with zero deliveries through a temporary `EmptyDeliveryPlanner` seam, so its status is `no_destinations`.

## 2. Scope
`OutboxableEvent` + the `RecordsAsOutboxEvent` trait; `OutboxRecorder` (`DbOutboxRecorder`); `RecordOptions`, `RecordedMessage`; `MessageDraft`, `MessageRecord`, `MessageStatus`, `MessageContext` + stack; `PayloadPolicy`; `MessageSerializer` (`JsonMessageSerializer`, payload encoding and envelope builder); `MessageRepository` (`DbMessageRepository`: insert-idempotent, find); the `MessageRecorded` event (after commit); the `WakeupNotifier` contract + `NullWakeupNotifier`; facade methods `record`, `transaction`, `withContext`, `context`; the exceptions of the recording family.

## 3. Explicit non-scope
Endpoints, planning, deliveries (P3); Redis wake-up (P4); workers.

## 4. Prerequisites
P1.

## 5. Architectural decisions applied
ADR-001 (same-connection transaction), ADR-017 (canonical text payload), ADR-002.

## 6. Required components
Recorder, serializer, message repository, context, facade (partial), events.

## 7. Required contracts
`OutboxableEvent`, `OutboxRecorder`, `MessageRepository`, `MessageSerializer`, `WakeupNotifier`, `DeliveryPlanner` (internal seam for P3).

## 8. Database changes
None (tables exist since P1).

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `src/Contracts/OutboxableEvent.php`, `OutboxRecorder.php` | Public contracts |
| `src/Domain/Message/*` | Drafts, records, status, context, payload policy |
| `src/Application/Recording/DbOutboxRecorder.php` | Orchestration: tenant → connection → transaction guard → validate → serialize → plan → insert → afterCommit |
| `src/Infrastructure/Database/Repositories/DbMessageRepository.php` | SQL |
| `src/Infrastructure/Serialization/JsonMessageSerializer.php` | Encoding |
| `src/Laravel/MessagingManager.php`, `Facades/Messaging.php` | Facade |

## 10. Implementation tasks
1. Domain value objects with validation (event type regex, lengths, schema version ≥ 1).
2. The serializer with canonical flags, a depth limit of 64, and the size check against `outbox.max_payload_bytes` (bytes of the encoded payload). Envelope builder per [transport-contracts](../api/transport-contracts.md#envelope-body) with golden files.
3. `DbMessageRepository::insert` using `ON CONFLICT … WHERE idempotency_key IS NOT NULL DO NOTHING RETURNING id` (PostgreSQL) and `ON DUPLICATE KEY UPDATE id = id` + SELECT (MySQL). Duplicate detection by comparing the generated and stored id. `IdempotencyConflict` on a hash mismatch.
4. Recorder: connection resolution per [connection-management](../tenancy/connection-management.md); `transactionLevel() > 0` guard; TenantContextMissing handling; draft creation with correlation from `MessageContext` (generate a UUIDv7 if absent).
5. After-commit: `DB::connection($c)->afterCommit(fn () => publish(MessageRecorded) + wakeup->notify(tenant))`. Verify behavior with nested transactions: the callback fires after the **outermost** commit (Laravel semantics; test it on each Laravel version).
6. `Messaging::transaction()` and `withContext()`.

## 11. Unit tests
`EventTypeTest`, `PayloadPolicyTest`, `SerializerTest` (golden envelope bytes, unicode, zero-fraction floats, slashes), `MessageContextStackTest`, `RecordOptionsTest`.

## 12. Integration tests
`RecordInsideTransactionTest`, `RecordWithoutTransactionThrowsTest`, `RecordWrongConnectionThrowsTest` (business transaction on connection B, LRM on A, so it throws), `RollbackTest`, `NestedTransactionAfterCommitTest`, `IdempotentRecordingTest` (same hash gives duplicate, different gives conflict, null gives always new), `PayloadLimitTest`, `MessageRecordedAfterCommitTest`, `TenantRequiredTest` (shared mode without a tenant throws).

## 13. Failure tests
A host exception after `record()` leaves no rows and no event. PostgreSQL: a duplicate key inside the host transaction does not abort the transaction (subsequent host statements still succeed). `ConcurrentIdempotentRecordingTest` (20 processes).

## 14. Security considerations
Payloads are never logged. Metadata is size-limited. Exceptions contain no payload data. The idempotency key length is validated to prevent index errors.

## 15. Dependencies on other phases
P1. It blocks P3.

## 16. Deliverables
A working `Messaging::record()` that persists messages (with zero deliveries for now), plus tests.

## 17. Acceptance criteria
- Atomicity proven by `RollbackTest` on both engines.
- The recorder refuses to run outside a transaction.
- The PostgreSQL duplicate path never raises an SQL error inside the host transaction.
- Exactly 1 INSERT (+1 SELECT on a duplicate) per record call (the planning SELECT is added in P3).

## 18. Definition of Done
Green matrix, PHPStan clean, public-api doc examples compile (doc snippet test), report written, approval requested.

## 19. Known risks
- Laravel's `afterCommit` semantics with `RefreshDatabase`-style test transactions. LRM's tests must not wrap tests in transactions (harness rule).
- Hosts that use `DB::beginTransaction()` on a different connection object obtained from `DB::connection('x')` are fine. Hosts that use raw PDO transactions bypass `transactionLevel()`, which is documented as unsupported.

## 20. AI-agent execution instructions
Do not add planning logic. Use the `DeliveryPlanner` seam returning an empty plan. Keep the facade surface to exactly the methods listed. Golden files are binding: if you change the envelope, stop and update [transport-contracts](../api/transport-contracts.md) first, then ask for approval.
