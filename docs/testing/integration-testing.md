# Integration Testing

## Harness

- A base class `IntegrationTestCase` (Testbench) with the data provider `engines()`, which gives one case for each server named in `LRM_TEST_DATABASES` (for example `pgsql18,mysql84`). Each test method runs on all of them, and skips when the variable is empty. Host and ports match `docker-compose.test.yml` (`LRM_TEST_DB_HOST` changes the host).
- Schema: each test drops every table and runs the migrations again, so it starts from an empty database. **No** wrapping transaction: many tests need real commits (afterCommit, workers in other processes).
- Separate-tenancy tests use two extra databases (`lrm_tenant_a`, `lrm_tenant_b`), which the containers create when they start (`docker/*/init.sql`).
- A local HTTP(S) receiver (`tests/Support/Receiver`): a small PHP socket server whose URL path says how it behaves (status, delay, headers, body size), recording requests to disk. It speaks TLS itself, with certificates from a test CA (`TestCertificates`) that is passed to LRM through `http.ca_bundle`. SSRF tests that need loopback targets use `security.allowed_cidrs = ['127.0.0.1/32']` **only** in tests that are not about SSRF.

## Integration tests by phase

| Phase | Tests |
|---|---|
| P1 | `MigrationSchemaSnapshotTest`, `MigrationRollbackTest`, `UnsupportedDriverTest` (sqlite throws), `CapabilityDetectionTest` (version parsing, MariaDB refusal through a stubbed version string, binlog check), `CheckConstraintTest`, `SeparateDbRoutingTest`, `ConnectionIdentityMismatchTest` |
| P2 | `RecordInsideTransactionTest`, `RecordWithoutTransactionThrowsTest`, `RecordWrongConnectionThrowsTest`, `RollbackTest`, `IdempotentRecordingTest`, `PayloadLimitTest`, `MessageRecordedAfterCommitTest` (the event and the wake-up), `NestedTransactionAfterCommitTest` |
| P3 | `CrossTenantPlanningTest`, `PlanningDeterminismTest`, `RecordQueryBudgetTest` (≤ 3 statements, 4 on MySQL with an idempotency key), `NoDestinationsTest`, `EndpointCrudAuditTest`, `ArchiveCancelsPendingTest`, `SecretEncryptedAtRestTest` |
| P4 | `ClaimTest` (eligibility, ordering, batch), `ClaimExplainTest` (index used), `BeginAttemptTest`, `ReleaseTest`, `RecoveryUnstartedTest`, `RecoveryAbandonedTest`, `SettleTest`, `WorkerSignalTest`, `SeparateDbWorkerTest` |
| P5 | `HttpDeliverySuccessTest`, `EnvelopeBytesStableTest`, `HeadersTest`, `TimeoutTest`, `ResponseLimitTest`, `NoRedirectTest`, `TlsVerificationTest`, `PinnedConnectionTest` |
| P6 | `RetryScheduleTest`, `RetryAfterTest`, `ExhaustionTest`, `PermanentImmediateDeadLetterTest`, `ReplayPreservesHistoryTest`, `DiscardSettlesMessageTest`, `PruneTest` (children-first, never non-terminal) |
| P7 | `SsrfIntegrationTest`, `DnsRebindingTest`, `RotationDualSignatureTest`, `CanarySecretTest` |
| P8 | `InboxIngestTest` (each response code), `InboxDedupConcurrencyTest`, `InboxProcessingTransactionTest` (also the policy for a message without a processor), `InboxCrashTest`, `InboxStaleLeaseTest`, `InboxRepositoryTest`, `InboxCommandsTest` (also pruning) |
| P9 | `CircuitOpensAfterThresholdTest`, `CircuitOpenDefersTest`, `ProbeSuccessClosesTest`, `ProbeFailureReopensWithBackoffTest`, `ProbeLeaseExpiryReacquireTest`, `StatusCommandTest` |
| P10 | `HealthCommandTest` (every check), `EventsAfterCommitTest`, `MetricsEmittedTest`, `OctaneContextBleedTest` |

## Query-count assertions

`DB::listen` counters assert the statement budgets: recording (≤ 3, or 4 on MySQL with an idempotency key), claim (PostgreSQL 1 statement inside a transaction; MySQL 3), healthy-path T4 (UPDATE delivery + INSERT attempt + SELECT FOR UPDATE message + SELECT counts + UPDATE message, or fewer when the message settles to unchanged), and zero breaker writes when the endpoint is healthy.
