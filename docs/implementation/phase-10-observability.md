# P10: Observability and Developer Experience

## 1. Objective
Make LRM observable and pleasant to adopt. That means the complete lifecycle events catalog, structured logging, the metrics contract and catalog, health checks, testing utilities, and safety under Octane and long-lived processes.

## 2. Scope
Audit and complete the [event-contracts](../api/event-contracts.md) catalog (every event fired at the correct point, after commit); the `observability.events.delivery_succeeded` toggle; `StructuredLogger` + the message catalog ([logging](../observability/logging.md)); `MetricsRecorder` + `NullMetricsRecorder` + `LogMetricsRecorder` + every metric in [metrics](../observability/metrics.md); the label cardinality guard (a test that fails on forbidden labels); `HealthChecker` + all checks + `messaging:health` (profiles, JSON, exit codes); `CorrelationMiddleware`; testing utilities `MessagingFake`, `FakeTransport` (public), `InboxRequestFactory` (public), `FrozenDbClock` helpers; Octane and long-process safety review.

## 3. Explicit non-scope
A Prometheus adapter package (documentation example only in P12); dashboards.

## 4. Prerequisites
P6, P8, P9.

## 5. Architectural decisions applied
Brief §10, ADR-016 (Redis only a WARNING in health).

## 6. Required components
As in Scope.

## 7. Required contracts
`MetricsRecorder`, `EventPublisher` (final), `HealthCheck` (internal: `id(): string`, `run(TenantContext): CheckResult`).

## 8. Database changes
None.

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `src/Application/Observability/*` | Health checker, backlog collector |
| `src/Infrastructure/Observability/*` | Recorders, logger |
| `src/Testing/*` | Fakes and factories (public API) |
| `src/Laravel/Console/HealthCommand.php` | Command |

## 10. Implementation tasks
1. An event audit table: for each event, the firing location and a test that asserts it fires once, after commit, with the documented fields and no forbidden data.
2. Logging through `StructuredLogger` everywhere. Remove any ad-hoc logging.
3. Metrics calls at the documented points. Exception-safe wrapping.
4. Health checks with cost bounds (measured on 1M rows).
5. The testing utilities with documentation examples tested as code.
6. Octane: a test that simulates two requests with different tenants in one application instance and asserts no context bleed. Review singletons for state.

## 11. Unit tests
`MetricLabelGuardTest`, `LogContextTest`, `HealthCheckUnitTests` (each check with fakes), `MessagingFakeTest`, `InboxRequestFactoryTest` (requests verify against the real verifier).

## 12. Integration tests
`EventsAfterCommitTest` (each event), `EventsNoForbiddenDataTest`, `MetricsEmittedTest`, `HealthCommandTest` (every check, exit codes 0/1/2/3), `HealthCostTest` (under 1 s with 1M rows), `OctaneContextBleedTest`, `ListenerExceptionIsolationTest`.

## 13. Failure tests
A throwing metrics recorder does not affect delivery. A throwing listener does not affect state. Health with the database down gives CRITICAL and exit 2, with no exception leaking to the output.

## 14. Security considerations
Events, logs and metrics are checked by the canary test. The health JSON contains no secrets or URLs beyond hosts.

## 15. Dependencies on other phases
P6, P8, P9. It blocks P11.

## 16. Deliverables
A complete observability surface and the DX utilities.

## 17. Acceptance criteria
Every event and metric in the catalogs is implemented and tested. Health detects all S19 conditions.

## 18. Definition of Done
Green matrix, report, approval.

## 19. Known risks
Event volume at scale. The toggle and the guidance mitigate it.

## 20. AI-agent execution instructions
Do not add labels or events that are not in the catalogs without updating the catalogs first. Keep the public testing API minimal and documented.
