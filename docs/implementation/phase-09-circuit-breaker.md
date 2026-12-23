# P9: Circuit Breaker and Operational Reliability

## 1. Objective
Protect failing endpoints and the worker fleet with a per-endpoint circuit breaker whose deferrals never consume attempts and whose half-open state admits exactly one probe. Give operators an accurate `outbox:status`.

## 2. Scope
`CircuitTransitions` (pure), `DbCircuitBreaker` (acquire, recordOutcome, upsert-if-missing), the `CircuitGate` stage (replacing Noop), deferral with jitter, outcome-counting rules ([circuit-breaker](../reliability/circuit-breaker.md#what-counts)), the events `CircuitOpened`, `CircuitHalfOpened`, `CircuitClosed`, `DeliveryDeferred`, the `outbox:status` command (including `--metrics` gauge push), and **OD-04 if approved** (`delivery.max_deferral_seconds` and `deferral_expired`).

## 3. Explicit non-scope
Per-endpoint rate limiting; adaptive thresholds.

## 4. Prerequisites
P5, P6.

## 5. Architectural decisions applied
ADR-009, ADR-007.

## 6. Required components
Breaker domain and infrastructure, gate stage, status command.

## 7. Required contracts
`CircuitBreaker` (final).

## 8. Database changes
None.

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `src/Domain/CircuitBreaker/*` | State machine |
| `src/Infrastructure/Database/CircuitBreaker/DbCircuitBreaker.php` | SQL |
| `src/Application/Pipeline/Stages/CircuitGate.php` | Gate |
| `src/Laravel/Console/OutboxStatusCommand.php` | Status |

## 10. Implementation tasks
1. The pure transitions with an exhaustive table test.
2. Acquire with a read, then a conditional probe UPDATE (T12, autocommit).
3. `recordOutcome` inside T4, between the delivery update and settle (the lock order), with no write on a healthy success.
4. Deferral: `release(defer = next_probe_at − now + jitter(0..5))`, `deferral_count + 1`, the `DeliveryDeferred` event.
5. A missing breaker row is upserted.
6. `outbox:status`: queries per [artisan-commands](../api/artisan-commands.md#outboxstatus-p9-done), the JSON output schema, and the MySQL estimate behavior.
7. OD-04 only if the user approves it. Otherwise the status and health report deferred age only.

## 11. Unit tests
`CircuitTransitionsTest`, `CooldownSequenceTest`, `OutcomeCountingTest`.

## 12. Integration tests
`CircuitOpensAfterThresholdTest`, `CircuitOpenDefersTest` (no attempt consumed), `ProbeSuccessClosesTest`, `ProbeFailureReopensWithBackoffTest`, `Probe4xxClosesTest`, `ProbeLeaseExpiryReacquireTest`, `HealthyEndpointNoWritesTest`, `MissingBreakerRowUpsertTest`, `StatusCommandTest` (both engines, JSON schema).

## 13. Failure tests
`ProbeExclusivityTest` (16 processes); a prober killed mid-probe leads to reacquisition after expiry; FI-8 with the breaker (opens and closes at least once, attempts bounded).

## 14. Security considerations
Breaker state reveals endpoint health to operators only (status and events), never to senders or receivers.

## 15. Dependencies on other phases
P5, P6. It blocks P10.

## 16. Deliverables
A breaker integrated into delivery, plus the status command.

## 17. Acceptance criteria
C6 is proven. Deferral never changes `attempt_count`. A healthy endpoint produces 0 breaker writes per delivery.

## 18. Definition of Done
Green matrix, OD-04 resolution recorded, report, approval.

## 19. Known risks
A thundering herd at `next_probe_at` is mitigated by deferral jitter. If benchmarks show churn, consider deferring to `next_probe_at + probe_lease` for non-probers (record it in an ADR update).

## 20. AI-agent execution instructions
Respect the lock order exactly. Never count `abandoned` or `internal_error` toward the breaker. Make no OD-04 change without explicit approval recorded in [open-decisions](../architecture/open-decisions.md).
