# Success Criteria

v1.0 is releasable only when every criterion below holds. Each one names its verification.

## Correctness

| # | Criterion | Verification |
|---|---|---|
| S1 | 0 lost and 0 phantom messages across 10,000 recordings with random host rollbacks (30%) | P11 `RecordingConsistencySoakTest`: counts of business rows equal counts of messages |
| S2 | 0 deliveries left non-terminal after a chaos run (random `kill -9` of workers every 2–10 s for 15 minutes, endpoints returning random 2xx/5xx/timeouts) once the system drains | P11 chaos suite on both engines |
| S3 | No attempt history row is ever updated or deleted except by pruning | DB trigger in the test schema that raises on UPDATE/DELETE of attempt tables. The suite runs with it enabled. |
| S4 | No delivery is attempted more than `max_attempts` times per budget | Assertion in the chaos suite |
| S5 | Inbox: processor side effects are applied exactly once under crash injection | P8 / P11 `InboxCrashTest` |
| S6 | Concurrency invariants C1–C7 hold | P4 / P9 / P11 suites |

## Security

| # | Criterion | Verification |
|---|---|---|
| S7 | Every SSRF test vector is blocked (private, loopback, link-local, metadata, IPv4-mapped IPv6, DNS rebinding, redirects) | [security-testing](../testing/security-testing.md) |
| S8 | Signatures follow the Standard Webhooks specification. It publishes no fixed vectors, so ours use its inputs and independently computed signatures (I-56) | `StandardWebhooksVectorsTest` |
| S9 | No secret, signature or `Authorization` value appears in logs, events, attempt rows or exceptions | A log-capture test with canary secrets |

## Quality and portability

| # | Criterion | Verification |
|---|---|---|
| S10 | PHPStan level 9 with no baseline entries for `src/` | CI |
| S11 | The full suite is green on the matrix: PHP 8.3/8.4/8.5 × Laravel 12/13 × PostgreSQL 15/18 × MySQL 8.4/9.x | CI matrix ([compatibility-matrix](../release/compatibility-matrix.md)) |
| S12 | Line coverage ≥ 90% for `src/Domain` and `src/Application`, and ≥ 80% overall. Mutation score indicator ≥ 75% for `src/Domain` (Infection, nightly) | CI reports |
| S13 | deptrac reports 0 violations | CI |

## Performance (targets, not results)

Targets are validated by the [performance-testing](../testing/performance-testing.md) plan on the reference environment. They are **goals**. No result is claimed until measured.

| # | Target |
|---|---|
| S14 | Recording overhead ≤ 3 statements per `record()` call with 0..10 endpoints (asserted by query count, not timing). On MySQL, 4 for a message with an idempotency key (I-28) |
| S15 | Claim latency p95 < 20 ms with 8 concurrent workers and 1M terminal + 10k pending rows (reference environment). Waived for v1.0, OD-27 |
| S16 | Worker memory stays flat (< 5% growth) over 1M processed deliveries |
| S17 | Benchmarks are reproducible: the scripts, environment description and raw output are committed |

## Operability

| # | Criterion | Verification |
|---|---|---|
| S18 | Every runbook procedure has been executed against a staging-like environment at least once | P11 checklist |
| S19 | `messaging:health` detects: database unreachable, unsupported server, missing index, read-only primary, backlog age over threshold, dead letters over threshold, open circuits | P10 tests |
