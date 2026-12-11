# P6: Retry, Recovery and Dead-Letter Engine

## 1. Objective
Make failure handling production-grade: exponential backoff with full jitter and Retry-After, strict exhaustion and class rules, a complete dead-letter workflow (inspect, replay, discard, audit), and retention pruning.

## 2. Scope
`ExponentialJitterRetryPolicy` (default binding; `FixedDelayRetryPolicy` stays as a test utility); `RandomSource`; pipeline enforcement of the exhaustion and class rule independent of the policy; `retry.status_overrides` with validation; `DeadLetterManager` (outbound: list with keyset pagination, attempts, payload, replay, discard); `DeadLetterFilter`; audit rows; the events `DeliveryRetryScheduled`, `DeliveryDeadLettered`, `DeliveryReplayed`, `DeliveryCancelled`, `MessageCompleted`, `MessageDeadLettered`; commands `outbox:retry-dead-letters`, `outbox:discard-dead-letters`, `outbox:prune`; the recovery integration (abandoned attempts now use the real policy).

## 3. Explicit non-scope
Inbox DLQ (P8, reusing these components); the circuit breaker (P9); the deferral age limit (OD-04, P9 if approved).

## 4. Prerequisites
P5.

## 5. Architectural decisions applied
ADR-008, ADR-015, ADR-002.

## 6. Required components
Policy, DLQ manager, commands, pruner.

## 7. Required contracts
`RetryPolicy` (final), `RandomSource`.

## 8. Database changes
None. Indexes for DLQ and prune exist since P1.

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `src/Domain/Retry/*` | Policy, decision, context |
| `src/Application/DeadLetters/DeadLetterManager.php` | Use cases |
| `src/Application/Retention/Pruner.php` | Batched pruning |
| `src/Laravel/Console/{RetryDeadLetters,DiscardDeadLetters,Prune}Command.php` | Commands |

## 10. Implementation tasks
1. The policy algorithm per [retry-policy](../reliability/retry-policy.md). Retry-After for transient only. A minimum of 1 s.
2. Pipeline guard: if `class != transient` or `attempt >= max`, dead-letter regardless of the policy.
3. Status overrides and validation.
4. The DLQ manager: queries using the DLQ indexes, keyset pagination on `(dead_lettered_at, id)`, joins to messages for event type and aggregate filters (bounded by `limit`).
5. Replay and discard in T10 batches of 100, with audit and settle. Spread calculation. Confirmation flow in the commands.
6. The pruner: select message ids (limit chunk) by `ix_outbox_messages_prune`; delete attempts by `delivery_id IN (…)`, then deliveries, then messages, in one transaction per chunk; sleep between chunks; max runtime.
7. Tenant-scope enforcement in the commands (exit 2).

## 11. Unit tests
`ExponentialJitterRetryPolicyTest` (+ distribution), `PolicyEnforcementTest` (a hostile policy that always retries is overridden), `StatusOverrideValidationTest`, `SpreadCalculatorTest`, `DeadLetterFilterTest`.

## 12. Integration tests
`RetryScheduleTest` (available_at within bounds in DB time), `RetryAfterTest`, `ExhaustionTest`, `PermanentImmediateDeadLetterTest`, `DeadLetterListPaginationTest`, `ReplayPreservesHistoryTest`, `ReplayConcurrencyTest`, `ReplayAuditTest`, `DiscardSettlesMessageTest`, `PruneTest` (children first; never non-terminal; dead letters only with the flag), `PruneMaxRuntimeTest`, `BulkCommandScopeTest`.

## 13. Failure tests
A crash mid-replay batch leaves either the whole batch or nothing. Prune interrupted: no orphans (FK RESTRICT would raise). FI-8 (flapping endpoint), short form.

## 14. Security considerations
Replay requires a reason and records the actor. The payload accessor is separate from the views. Audit rows have no foreign key, so pruning cannot erase the evidence.

## 15. Dependencies on other phases
P5. It blocks P8, P9 and P10.

## 16. Deliverables
The full outbound failure lifecycle and operator tooling.

## 17. Acceptance criteria
- The retry distribution is within tolerance.
- No delivery exceeds max attempts in the chaos-lite run.
- Replay never deletes or renumbers attempts.
- Prune never deletes a non-terminal row (an assertion query after every prune test).

## 18. Definition of Done
Green matrix, report, approval.

## 19. Known risks
Large DLQ replays can create load spikes. `--spread` and the circuit breaker (P9) mitigate this. Document the guidance in the runbook.

## 20. AI-agent execution instructions
Never implement replay as delete-and-reinsert. Never reset `attempt_count`. Commands must default to the safe behavior (confirmation, tenant scope). Keep pruning chunked even when the table is small.
