# Phase 10 Report: observability and developer experience

Date: 2026-12-14. **Approved by the maintainer on 2026-12-23**; pushed in nine commits (`0a8219c..c359d6b`). The commits are listed at the end.

## Completed functionality

**Metrics** (`MetricsRecorder`, `MetricCatalog`, `GuardedMetrics`, `EventMetrics`, `MeteredEventPublisher`, `MeteredClaimStrategyFactory`, `BacklogCollector`)

- The `MetricsRecorder` contract (`increment`, `gauge`, `observe`) with `NullMetricsRecorder` (the default) and `LogMetricsRecorder`. A host recorder is named in `observability.metrics_recorder` and checked at boot.
- `MetricCatalog` is the one list of metrics, their types and their labels, plus the labels that are never allowed. `GuardedMetrics` wraps whatever is configured: it refuses anything not in the catalog, catches whatever the recorder throws, and logs at most one warning a minute (I-86).
- Every event is counted when it is published, so only committed work is counted. Claims, internal errors and settle repairs are recorded where they happen.
- Backlog and circuit gauges: a worker sets them once per `backlog_collect_interval_seconds` in `single` and `shared` mode, and only when a recorder is configured; `outbox:status --metrics` sets them from its report (OD-22 resolved, OD-23, I-85).

**Logging** (`StructuredLogger`)

- Added to every class that logs: standard keys, `messaging.direction`, secrets, payloads, headers and tokens removed from context, `lease` shortened to 8 characters, a failing channel never reaches the caller (I-88). `observability.log_level=info` raises successful deliveries to INFO.
- The message catalog now lists all 20 messages that the code already wrote and the docs did not (I-87).

**Events**

- The audit table is in [event-contracts](../../api/event-contracts.md#audit-p10): every event, where it is published, and the test that proves it.
- `observability.events.delivery_succeeded=false` stops dispatching `DeliverySucceeded` but keeps the counters.
- `failureClass` on both dead-letter events, `source` on `InboxMessageProcessed` and `endToEndSeconds` on `DeliverySucceeded` (I-84, I-93), all nullable and last.

**Health** (`messaging:health`, `HealthChecker`, 14 checks in `Application/Observability/Health`, `DbHealthProbe`)

- Reachable, capabilities, certified version, writable, migrations, clock skew, backlog age, expired leases, dead letters, deferred age, open circuits, secrets decryptable, Redis, and the settings checks (circuit breaker off, insecure HTTP and the like).
- Exit 0 for OK and INFO, 1 for WARNING, 2 for CRITICAL, 3 for UNKNOWN and for bad options. A database that is down gives CRITICAL, exit 2 and no exception in the output. `--profile=inbox` runs only the readiness checks.
- Every query has an index or a limit and a server-side time limit (I-81).

**Developer experience**

- `Messaging::fake()` with four assertions; `Testing\FakeOutboxRecorder`, `Testing\FrozenClock` (now public), `Testing\InboxRequestFactory` and `Testing\FakeTransport` are documented in [test-utilities](../../testing/test-utilities.md), and a test parses every code block on that page and runs the ones that can run without a database.
- `CorrelationMiddleware`, alias `messaging.correlation`.
- Octane: `OctaneContextBleedTest` (two requests for two tenants through one application) and `LongLivedBindingsTest`, which fails when a singleton is added without being reviewed (I-91).

## Files created / modified

| Area | Created | Modified |
|---|---|---|
| Domain | `Observability/{MetricType,MetricCatalog,ObservabilitySettings,HealthStatus,CheckResult,HealthThresholds,TenantHealth,HealthReport,DatabaseFacts,HealthTarget,ConfigurationFacts,HealthProfile}` | `Status/TenantStatus` |
| Contracts | `MetricsRecorder`, `HealthCheck`, `HealthProbe`, `RedisPing` | |
| Application | `Observability/{EventMetrics,MeteredEventPublisher,BacklogCollector,HealthChecker}`, `Observability/Health/*` (14 checks) | `Dispatch/{OutboxWorker,WorkerRun,LeaseRecovery}`, `Inbox/{InboxLeaseRecovery,InboxProcessorRunner}`, `Pipeline/{DeliveryPipeline,AttemptCompletion}`, `Operations/DatabaseScopes` |
| Infrastructure | `Observability/{NullMetricsRecorder,LogMetricsRecorder,GuardedMetrics,StructuredLogger,MeteredClaimStrategyFactory}`, `Database/Repositories/DbHealthProbe`, `Redis/RedisPingProbe` | `Database/Repositories/DbStatusReader` |
| Integration | `Console/HealthCommand`, `Http/Middleware/CorrelationMiddleware` | `Settings`, `ConfigValidator`, `ReliableMessagingServiceProvider`, `MessagingManager`, `Facades/Messaging`, `Console/{OutboxWorkCommand,InboxWorkCommand,OutboxStatusCommand}`, three events |
| Testing (public) | `FakeOutboxRecorder`, `MessagingFake`, `Testing\FrozenClock` | |
| Docs | this report, `testing/test-utilities` | `status`, `consistency-review` (I-78 to I-91), `open-decisions` (OD-22 resolved, OD-23), `contracts`, `public-api`, `facade-design`, `artisan-commands`, `event-contracts`, `logging`, `metrics`, `health-checks`, `CHANGELOG` |

## Database changes

None.

## Tests executed and results

| Command | Result |
|---|---|
| `composer ci` (PHP 8.6.0, `pgsql18`, `mysql84`, Redis container running), after the review fixes and again on each of the nine commits alone | pint, PHPStan level 9 and deptrac (0 violations) clean on every commit. PHPUnit on the last: **OK, 2409 tests, 15 skipped.** It was 2213 before this phase. Each commit on its own: 2224, 2276, 2290, 2302, 2321, 2374, 2400, 2409, and the same for the docs commit. |
| Skipped | The same 15 as in Phase 9: 2 Redis test classes (no `redis` PHP extension here) and the 8 `NetworkFaultTest` cases (the Toxiproxy container is not reachable from WSL). |
| `HealthCostTest` with 1,000,000 finished rows | A whole `messaging:health` run: 16, 18 and 15 ms on PostgreSQL 18; 18, 18 and 18 ms on MySQL 8.4. The criterion is under 1 s. The default is 100,000 rows (`LRM_TEST_HEALTH_ROWS=1000000` for the full size). |
| New tests, 3 runs in random order | Stable: 179 tests, 5026 assertions each. |
| Not run | PHP 8.3, 8.4 and 8.5, `pgsql15` and `mysql9`, Toxiproxy-enabled tests, Redis tests. The status file asks for PHP 8.3 before a phase is finished. |

New tests: unit `MetricLabelGuardTest` (also checks the docs against the catalog and the log and null recorders), `LogContextTest` (also fails when the code writes a message that the log catalog does not list), `EventMetricsTest` (29), `HealthCheckUnitTest` (17), `MessagingFakeTest`, `InboxRequestFactoryTest`, `PublicTestingExamplesTest`; architecture `LongLivedBindingsTest`; integration `MetricsEmittedTest`, `EventsAfterCommitTest`, `InboxEventsAfterCommitTest`, `EventsNoForbiddenDataTest`, `HealthCommandTest` (32), `HealthCostTest`, `BacklogGaugesTest`, `CorrelationMiddlewareTest`, `OctaneContextBleedTest`; failure `ThrowingMetricsRecorderTest`, `ListenerExceptionIsolationTest`.

## Acceptance criteria

| Criterion | Evidence |
|---|---|
| Every event is published once, after commit | `EventsAfterCommitTest` and `InboxEventsAfterCommitTest` record the transaction level at each publish and require 0; the audit table maps each event to a test. |
| No forbidden data in events, logs or metrics | `EventsNoForbiddenDataTest`: one outbound run (one success, seven failures with a response body that quotes the secret and the payload, then recovery) at `log_level=info`; the payload, response-body and secret canaries, `whsec_` and `v1,` are searched for in every event, log line and metric. A second test checks that no event class has a property that could carry a secret, a payload, a header, a URL or a response excerpt. **There is no inbox run in the canary test**; the inbox events are covered by the property check only. |
| Every metric in the catalog is implemented and labelled only as allowed | `MetricsEmittedTest`, `EventMetricsTest`, `BacklogGaugesTest`; `GuardedMetrics` refuses the rest at run time; `MetricLabelGuardTest` keeps docs and code the same list. |
| A throwing recorder or listener changes nothing | `ThrowingMetricsRecorderTest`, `ListenerExceptionIsolationTest`: deliveries and state are the same, and the warning is logged once. |
| Health detects the S19 conditions, exit codes 0, 1, 2, 3 | `HealthCommandTest` (every check, both engines, the database down, bad options, the inbox profile, tenants in all three modes) and `HealthCheckUnitTest`. |
| Health costs under 1 s with 1M rows | `HealthCostTest`, 15 to 18 ms. |
| Health JSON holds no secrets or URLs | `HealthCommandTest`: an undecryptable secret is reported CRITICAL without its text, and a database that is down is reported without a message or a host (`test_a_database_that_is_down_is_critical_exit_two_and_leaks_nothing`). Health output is not run against a URL canary. |
| Documentation examples are tested as code | `PublicTestingExamplesTest` parses every block and runs the transport and clock examples; `MessagingFakeTest` and `InboxRequestFactoryTest` run the other two. |
| No context bleed under Octane | `OctaneContextBleedTest` (two tenants, one application, a request that fails, a request with no tenant after one with a tenant) and `LongLivedBindingsTest`. |

## Deviations and decisions

- I-78 to I-97 in [consistency-review](../../architecture/consistency-review.md): the `HealthCheck::run` signature takes a `HealthTarget` (I-78); `deferred_age` is INFO until OD-04 (I-79); how tenants are keyed in the health report (I-80); `--tenant-timeout` is enforced by the server and between checks (I-81); `--recovery-interval` (I-82); label values for the inbox metrics (I-83); new event fields (I-84); gauges and tenancy modes (I-85); where the guard lives (I-86); log catalog drift (I-87); log redaction (I-88); `FrozenDbClock` became a public `FrozenClock` (I-89); what `fake()` swaps (I-90); the singleton review (I-91).
- OD-22 is resolved by building `--metrics`. **OD-23** (gauges in `separate` mode are set by `outbox:status --metrics`, not by workers) was accepted by the maintainer on 2026-12-23.
- `DbStatusReader::oldest()` now skips a null `MIN()`. A row with `dead_lettered_at` null (written by hand, or by a bulk seed) used to crash `outbox:status`. A hardening found by `BacklogGaugesTest`.
- `HealthCostTest` defaults to 100,000 rows so that the suite stays quick. The 1,000,000-row run was made by hand and is the number above.

## Checks on the tests themselves

- Mutations, each caught: the logger no longer dropping forbidden keys; no `lease` shortening; a guard that lets recorder exceptions out; exit codes 2 and 3 swapped; no `X-Correlation-Id` on the response; events not counted; the `tenant.timeout` id renamed; a worker that collects the backlog without a recorder (`BacklogGaugesTest`, `HealthyEndpointNoWritesTest`). Every mutant was reverted and the tree re-checked.
- The first full run after the later slices found a real regression: workers made backlog queries with no recorder configured, and `HealthyEndpointNoWritesTest` caught it. Fixed, with its own test.
- Not done: a mutation run with Infection and a canary run for the inbox path.

## Review of the diff

`/code-review high` on the whole tree found eight things. All were checked against the code; all eight were real, and each is fixed or documented (findings I-92 to I-97):

- `messaging:health --tenant=<typo>` said OK (exit 0) because no tenant was checked. Now UNKNOWN, exit 3 (`SeparateDbOperatorCommandsTest`).
- `outbox:status --metrics` with `--endpoint` or `--tenant` pushed partial totals, and zeroed the inbox gauges. Now refused, exit 2 (`BacklogGaugesTest`). A worker that serves only some tenants no longer sets gauges.
- `messaging_delivery_end_to_end_seconds` was catalogued and never emitted. Now emitted (`MetricsEmittedTest`).
- The `inbound` side of `messaging_lease_expirations_total` and `messaging_worker_internal_errors_total` was never emitted. Now emitted (`InboxMetricsTest`).
- The log key filter dropped sizes such as `payload_bytes`; sizes are kept now (`LogContextTest`).
- The MySQL secrets sample was not bounded by the server. Now bounded.
- The Redis ping ignores the time it is given. Not fixed: documented, because it can only be bounded through the Redis client's own settings and the `redis` extension is not installed here to test a change.

## Known issues and risks

- Not run on PHP 8.3, 8.4 and 8.5, `pgsql15` and `mysql9`, or with Redis and Toxiproxy (above).
- Backlog gauges are totals over a database. In `separate` mode they need a scheduled `outbox:status --metrics`.
- A health check whose query the server stops is UNKNOWN, not a failure of the system. Monitoring should treat exit 3 as "could not tell".
- `outbox.deferred_age` is bounded to the 10,000 earliest-due pending rows. Past that it understates the age.
- `CHANGELOG.md` has the Phase 9 entry below `### Removed` (committed that way in Phase 9). Left alone.

## Remaining work for later phases

- P11 (production hardening): benchmarks (deferral churn, status and health queries on production-sized data, the cost of the metered publisher at high event volume).
- P12: a Prometheus adapter example for `MetricsRecorder` and the documentation pass.
- OD-04: whether deferral is bounded.

## Commits

1. `feat: add the metrics contract, its catalog and the guarded recorder` (Contracts, `Domain/Observability` metrics part, `Infrastructure/Observability` recorders, settings and config validation, `MetricLabelGuardTest`)
2. `feat: count events and record metrics at the documented points` (`EventMetrics`, `MeteredEventPublisher`, claim decorator, pipeline and recovery changes, new event fields, `EventMetricsTest`, `MetricsEmittedTest`, `ThrowingMetricsRecorderTest`)
3. `feat: log through StructuredLogger and complete the message catalog` (`StructuredLogger`, provider wiring, logging docs, `LogContextTest`)
4. `feat: set backlog gauges from workers and outbox:status --metrics` (`BacklogCollector`, worker change, status reader hardening, `BacklogGaugesTest`)
5. `test: audit that every event is published once after commit and holds no forbidden data` (`EventsAfterCommitTest`, `InboxEventsAfterCommitTest`, `EventsNoForbiddenDataTest`, `ListenerExceptionIsolationTest`, event audit table)
6. `feat: add the messaging:health command` (the health domain, probe, checks, command, `HealthCommandTest`, `HealthCheckUnitTest`, `HealthCostTest`)
7. `feat: add Messaging::fake(), the testing utilities and the correlation middleware` (`Testing\*`, facade, middleware, their tests, `test-utilities.md`)
8. `test: guard against context bleed under Octane` (`OctaneContextBleedTest`, `LongLivedBindingsTest`)
9. `docs: add the Phase 10 report and record the observability decisions`

Each was built on its own from the full work and passed `composer ci` (pint, PHPStan, deptrac, PHPUnit on `pgsql18` and `mysql84`) before it was committed, as the project rules say. The 1,000,000-row health run and the random-order runs were made on the whole tree.

## Ready for review: yes (approved 2026-12-23)
