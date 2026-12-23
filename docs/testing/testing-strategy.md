# Testing Strategy

## Pyramid and suites

| Suite | Directory | Database | Runs in | Purpose |
|---|---|---|---|---|
| Unit | `tests/Unit` | none | Every PR, all PHP versions | Domain and pure logic: retry, classification, settlement, transitions, SSRF classification, redaction, signing |
| Architecture | `tests/Architecture` + deptrac + PHPStan rules | none | Every PR | Layering, forbidden SQL locations, constant-time rule, TenantContext-first rule |
| Integration | `tests/Integration` | Real PostgreSQL **and** MySQL (Docker) | Every PR (PostgreSQL 18 + MySQL 8.4); nightly full matrix | Repositories, claiming SQL, migrations, recording in transactions, pipeline with a local HTTP server |
| Concurrency | `tests/Concurrency` | Real databases, multiple OS processes | Every PR (short), nightly (long) | Invariants C1–C7 |
| Security | `tests/Security` | Some with a database | Every PR | SSRF vectors, signatures, canary secrets, isolation |
| Failure injection | `tests/Failure` | Real databases + kill -9 + fault proxy | Nightly + release | Crash points R1–R13 |
| Performance | `benchmarks/` | Reference environment | Release candidates, on demand | Throughput and latency baselines (no invented results) |

## Principles

1. **Real databases for anything involving SQL.** SQLite is never used, because it has neither SKIP LOCKED nor comparable locking semantics. Every integration test runs on both engines through the data provider `IntegrationTestCase::engines()`.
2. **One behavioral suite for both engines.** Engine-specific tests exist only for engine-specific SQL (for example `EXPLAIN` assertions and `xmax`). Everything else is shared, which is how G4 (identical behavior) is verified.
3. **Database time is controlled by moving data, not clocks.** To expire a lease, the test updates `lease_expires_at` into the past. To make a retry eligible, it updates `available_at`. `FrozenClock` and `SettableClock` are used only for in-process durations.
4. **Processes, not threads, for concurrency.** PHP has no shared-memory threads in tests. Concurrency tests spawn `php tests/Support/worker.php` processes with `proc_open`, synchronized by a barrier file, and assert on the final database state.
5. **Every invariant has a mutation check.** For C1 and C3, the suite includes a "sabotaged" variant (the conditional `lease_token` guard removed through a test-only subclass), and the test must fail. This shows that the test can detect the bug it targets.
6. **Deterministic randomness.** `SeededRandomSource` for jitter. Failures print the seed.
7. **Test the documented guarantee, not the implementation.** Assertions are phrased as the invariants in [delivery-guarantees](../architecture/delivery-guarantees.md) and [concurrency-model](../architecture/concurrency-model.md).

## Tooling

PHPUnit (`^11.5 || ^12`), Orchestra Testbench (`^10 || ^11`), Docker Compose (`docker-compose.test.yml`: postgres:15, postgres:18, mysql:8.4, mysql:9; a local HTTPS test server with a self-signed CA injected through `http.ca_bundle`), Infection (mutation, `src/Domain`; removed for now, OD-24), PHPStan level 9 + Larastan, deptrac, Pint. All exact versions are verified in P0.

## CI matrix

| Axis | PR | Nightly / release |
|---|---|---|
| PHP | 8.3, 8.5 | 8.3, 8.4, 8.5 (+ 8.6 allowed-failure) |
| Laravel | 12, 13 | 12, 13 |
| Database | pgsql 18, mysql 8.4 | pgsql 15, 16, 17, 18; mysql 8.4, 9.x |
| Suites | unit, architecture, integration, security, concurrency (short) | + concurrency (long), failure injection (mutation is off, OD-24) |

## Phase gates

Every phase lists required tests. A phase is done only when its tests pass on both engines and the cumulative suite stays green ([agent-handoff](../implementation/agent-handoff.md)).
