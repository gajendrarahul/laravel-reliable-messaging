# Phase 9 Report: the circuit breaker and `outbox:status`

Date: 2026-12-14. **Nothing is committed.** The work is in the working tree for the maintainer to review (the handoff says not to commit unless asked). A suggested commit split is at the end.

## Completed functionality

**The breaker** (`CircuitTransitions`, `DbCircuitBreaker`, `CircuitGate`)

- Each endpoint's circuit is closed, open or half-open. Five counted failures in a row open it; the cooldown is 60, 120, 240, 480 and then 900 seconds. When it is due, exactly one delivery wins the probe (a conditional `UPDATE`); the others wait. A successful probe, or a permanent 4xx, closes it. A failed probe reopens it with the next cooldown. A probe that never reports back can be taken over after its lease.
- What counts is `OutcomeCounting`, a pure function of the outcome and the failure code: network errors, timeouts, 5xx, 408, 425, 429 and `tls_handshake_failed` are failures; `internal_error`, `abandoned`, security and configuration failures say nothing; a permanent 4xx proves the endpoint answered.
- `CircuitTransitions` is the whole state machine with no database, and `DbCircuitBreaker` stores what it decides. Times come from the database clock.
- A deferral never uses an attempt: `CircuitGate` releases the delivery with `deferral_count + 1` and a delay of the time left plus 0 to 5 seconds of jitter. A missing breaker row is created on the spot.
- A healthy endpoint costs one `SELECT` in `acquire` and no writes (see I-73).
- `circuit_breaker.enabled = false` binds `NoopCircuitBreaker` again.
- Events: `CircuitOpened` and `CircuitClosed` (raised in T4, published after commit), `CircuitHalfOpened` (published by the gate), `DeliveryDeferred` (circuit, probe and disabled endpoint; `EndpointGate` now raises it too).
- `circuit_breaker.*` is validated at boot (`ConfigValidatorCircuitTest`), and `probe_lease_seconds = null` means `delivery.lease_seconds`.

**`outbox:status`** (`OutboxStatusCommand`, `StatusReporter`, `DbStatusReader`)

- Read-only. Per tenant: deliveries by status, the oldest eligible pending age, in-flight deliveries and those with an expired lease, dead letters with the oldest age, circuits by state with the names of open ones, deferred deliveries with the oldest age, messages and inbox messages by status. Options `--tenant`, `--all-tenants`, `--endpoint`, `--exact`, `--json`.
- On MySQL, finished states are estimated for the whole database unless `--exact` (I-77).
- `--metrics` is refused with exit 2 until Phase 10 creates the metrics recorder (OD-22).

## Files created / modified

| Area | Created | Modified |
|---|---|---|
| Domain | `Circuit/{CircuitState,CircuitSettings,CircuitSignal,OutcomeCounting,CircuitSnapshot,CircuitChange,CircuitStep,CircuitAcquisition,CircuitTransitions}`, `Status/{StatusRequest,TenantStatus,DatabaseStatus}` | `Circuit/CircuitDecision` (carries the failure count seen) |
| Contracts | `StatusReader` | `CircuitBreaker` (I-71) |
| Application | `Status/{StatusReporter,StatusReport}` | `Pipeline/Stages/{CircuitGate,EndpointGate}`, `Pipeline/AttemptCompletion` |
| Infrastructure | `Database/CircuitBreaker/DbCircuitBreaker`, `Database/Repositories/DbStatusReader` | `Circuit/NoopCircuitBreaker` |
| Integration | `Events/Circuit/{CircuitOpened,CircuitHalfOpened,CircuitClosed}`, `Events/Outbox/DeliveryDeferred`, `Laravel/Console/OutboxStatusCommand` | `Laravel/{Settings,ConfigValidator,ReliableMessagingServiceProvider}` |
| Tests | see below | `FlappingEndpointTest` (breaker off, it tests retries), `EndpointGateTest`, `Support/{DispatchRoles,worker.php}` |
| Docs | this report | `status`, `consistency-review` (I-71 to I-77), `open-decisions` (OD-22, OD-04 note), `contracts`, `artisan-commands`, `circuit-breaker`, `CHANGELOG` |

## Database changes

None. The `outbox_circuit_breakers` table and its CHECK constraints come from Phase 1.

## Tests executed and results

| Command | Result |
|---|---|
| `composer ci` (PHP 8.6.0, `pgsql18`, `mysql84`, Redis container running) | pint, PHPStan level 9 and deptrac (0 violations) clean. PHPUnit: **OK, 2213 tests, 67768 assertions, 15 skipped.** It was 2072 before this phase. |
| Skipped | 2 Redis test classes (the `redis` PHP extension is not installed here) and the 8 `NetworkFaultTest` cases. The Toxiproxy container uses host networking, which this Docker setup does not expose to the WSL host, so the API on port 8474 refuses connections. With `LRM_TEST_TOXIPROXY_PORT=8474` those 8 errored in the baseline run before any change (`Connection refused` on the Toxiproxy API), so they are an environment problem, not something this phase changed. They were not run with the variable set after the changes. |
| Not run | PHP 8.3 (the Docker run was blocked by the permission classifier), PHP 8.4 and 8.5, `pgsql15` and `mysql9`. The status file says to run PHP 8.3 before finishing a phase, so this still needs doing. |

New tests: unit `CircuitTransitionsTest` (every row of the doc's tables), `CooldownSequenceTest`, `OutcomeCountingTest`, `ConfigValidatorCircuitTest`; integration `CircuitOpensAfterThresholdTest`, `CircuitOpenDefersTest`, `ProbeSuccessClosesTest`, `ProbeFailureReopensWithBackoffTest`, `Probe4xxClosesTest`, `ProbeLeaseExpiryReacquireTest`, `HealthyEndpointNoWritesTest`, `MissingBreakerRowUpsertTest`, `StatusCommandTest`; `Concurrency/ProbeExclusivityTest`; `Failure/ProbeCrashTest`, `Failure/FlappingEndpointWithBreakerTest`. All database tests run on both engines.

## Acceptance criteria

| Criterion | Evidence |
|---|---|
| C6: one probe, however many ask | `ProbeExclusivityTest`: 16 processes, three rounds, exactly one `AllowProbe` each time, and the stored token is the winner's. Also with an expired probe. |
| Deferral never changes `attempt_count` | `CircuitOpenDefersTest`: no attempt, no request, `deferral_count + 1`; twelve deliveries with three attempts each stay pending through a long outage and only the five that opened the circuit have an attempt. |
| A healthy endpoint produces 0 breaker writes | `HealthyEndpointNoWritesTest`: 40 deliveries, 40 `SELECT`s and no `UPDATE`, `INSERT` or locking read on the breaker table. |
| Threshold, backoff, 4xx probe, probe lease expiry | `CircuitOpensAfterThresholdTest` (also a tenant's own breaker row in shared mode), `ProbeFailureReopensWithBackoffTest` (120, 240, 480, 900, 900, 900), `Probe4xxClosesTest`, `ProbeLeaseExpiryReacquireTest`. |
| A prober killed mid-probe | `ProbeCrashTest`: killed with SIGKILL, the circuit stays half-open, the abandoned attempt is ignored, the probe is taken over after its lease and the circuit closes. |
| FI-8 with the breaker | `FlappingEndpointWithBreakerTest`: 60 deliveries and a flapping endpoint; the circuit opens and closes, every delivery ends delivered or dead-lettered within its attempts, and requests equal attempts. |
| A missing row is upserted | `MissingBreakerRowUpsertTest`. |
| `outbox:status` on both engines, JSON schema | `StatusCommandTest` (16 cases, including shared mode with several tenants), and `SeparateDbOperatorCommandsTest` for a database per tenant, a chosen tenant and a broken one. |

## Deviations and decisions

- I-71 to I-77 in [consistency-review](../../architecture/consistency-review.md): `recordOutcome` takes the failure code and returns a `CircuitChange`; deferral targets; the zero-write rule; a locking read instead of one guarded UPDATE for failures; where `CircuitHalfOpened` is published; the deferred age; the MySQL estimate.
- The state machine lives in `Domain/Circuit` next to the existing `CircuitDecision`, not in `Domain/CircuitBreaker` as the file table in phase-09 §9 says. Nothing else depends on the folder name.
- OD-22: `--metrics` is refused until Phase 10. **Pending review.**
- **OD-04 is not built**, because it is not confirmed: deferral is unbounded, and `outbox:status` reports the deferred age. The maintainer decides whether to add `delivery.max_deferral_seconds` and `deferral_expired`.

## Checks on the tests themselves

- The new tests were run four times in random order: stable (147 tests each).
- Four deliberate breaks were each caught: a success that always writes (`HealthyEndpointNoWritesTest`), a probe `UPDATE` without its condition (`ProbeExclusivityTest`, `ProbeSuccessClosesTest`), an abandoned attempt counted as a failure (`OutcomeCountingTest`), and a cooldown with no cap (`CooldownSequenceTest`, `ProbeFailureReopensWithBackoffTest`). The files were restored and checked by checksum.

## Known issues and risks

- `NetworkFaultTest` and the Redis tests could not run here (above). PHP 8.3, 8.4 and 8.5 and the `pgsql15` and `mysql9` servers were not tried.
- A success whose `acquire` saw zero failures does not reset a count that another worker raised in between (I-73). The next success does.
- A failure or probe outcome takes a row lock on the endpoint's breaker row. Failing endpoints are the rare case, and the lock is held only for the rest of T4.
- The thundering herd at `next_probe_at` is spread by the jitter only. The phase file says to consider deferring non-probers to `next_probe_at + probe_lease` if benchmarks show churn; not measured yet (Phase 11).
- `outbox:status` on PostgreSQL counts finished rows exactly, which scans a big table. Not measured.

## Remaining work for later phases

- P10: `MetricsRecorder` and `--metrics` (OD-22), the `messaging_circuits` and `messaging_deliveries_deferred_total` metrics, the health checks (open circuits, deferred age, breaker disabled gives WARNING).
- P11: benchmark the deferral churn and the status queries.

## Suggested commits

1. `feat: add the circuit breaker state machine and its settings` (Domain/Circuit, the config, unit tests)
2. `feat: store circuit breaker state and let the pipeline defer by it` (`DbCircuitBreaker`, the contract change, gate, events, integration tests, `FlappingEndpointTest` change)
3. `feat: add outbox:status` (status classes, command, `StatusCommandTest`)
4. `test: race for the probe, kill a prober, flap an endpoint behind the breaker` (the `Concurrency` and `Failure` tests, `worker.php` roles)
5. `docs: add the Phase 9 report and record the circuit breaker decisions`

Each needs `composer ci` run on it alone before it is committed, as the project rules say; this slice has only been run as a whole.

## Ready for review: yes
