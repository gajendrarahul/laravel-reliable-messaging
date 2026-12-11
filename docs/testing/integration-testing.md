# Integration Testing

## Harness

- A base class `IntegrationTestCase` (Testbench) with the data provider `engines(): ['pgsql' => …, 'mysql' => …]`. Each test method runs on both. Connection settings come from env (`LRM_PG_*`, `LRM_MYSQL_*`) and match `docker-compose.test.yml`.
- Schema: migrations run once per engine per test process. Each test truncates LRM tables (`TRUNCATE … CASCADE` on PostgreSQL; `SET FOREIGN_KEY_CHECKS=0` plus truncate on MySQL, only on the test connection). **No** wrapping transaction: many tests need real commits (afterCommit, workers in other processes).
- Separate-tenancy tests create two extra databases (`lrm_tenant_a`, `lrm_tenant_b`) per engine at suite start, and drop them at the end.
- A local HTTP(S) receiver (`tests/Support/Receiver`): a PHP built-in server plus a scripted-response file (status, delay, headers, body size), recording requests to disk. TLS goes through a small stunnel or Caddy container with a test CA that is passed to LRM through `http.ca_bundle`. SSRF tests that need loopback targets use `security.allowed_cidrs = ['127.0.0.1/32']` **only** in tests that are not about SSRF.

## Required integration tests by phase

| Phase | Tests |
|---|---|
| P1 | `MigrationSchemaSnapshotTest`, `MigrationRollbackTest`, `UnsupportedDriverTest` (sqlite throws), `CapabilityDetectionTest` (version parsing, MariaDB refusal through a stubbed version string, binlog check), `CheckConstraintTest`, `TenantConnectionResolverTest`, `SeparateDbRoutingTest` |
| P2 | `RecordInsideTransactionTest`, `RecordWithoutTransactionThrowsTest`, `RecordWrongConnectionThrowsTest`, `RollbackTest`, `IdempotentRecordingTest`, `PayloadLimitTest`, `AfterCommitWakeupTest`, `MessageRecordedAfterCommitTest` |
| P3 | `CrossTenantPlanningTest`, `PlanningDeterminismTest`, `RecordQueryBudgetTest` (≤ 3 statements), `NoDestinationsTest`, `EndpointCrudAuditTest`, `ArchiveCancelsPendingTest`, `SecretEncryptedAtRestTest` |
| P4 | `ClaimTest` (eligibility, ordering, batch), `ClaimExplainTest` (index used), `BeginAttemptTest`, `ReleaseTest`, `RecoveryUnstartedTest`, `RecoveryAbandonedTest`, `SettleTest`, `WorkerSignalTest`, `SeparateDbWorkerTest` |
| P5 | `HttpDeliverySuccessTest`, `EnvelopeBytesStableTest`, `HeadersTest`, `TimeoutTest`, `ResponseLimitTest`, `NoRedirectTest`, `TlsVerificationTest`, `PinnedConnectionTest` |
| P6 | `RetryScheduleTest`, `RetryAfterTest`, `DeadLetterTest`, `ReplayPreservesHistoryTest`, `DiscardTest`, `PruneTest` (children-first, never non-terminal) |
| P7 | `SsrfIntegrationTest`, `DnsRebindingTest`, `RotationDualSignatureTest`, `CanarySecretTest` |
| P8 | `InboxIngestTest` (each response code), `InboxDedupTest`, `InboxProcessingTransactionTest`, `InboxCrashTest`, `InboxStaleLeaseTest`, `InboxUnhandledPolicyTest`, `InboxPruneTest` |
| P9 | `CircuitOpenDefersTest`, `ProbeTest`, `StatusCommandTest` |
| P10 | `HealthCommandTest` (every check), `EventsAfterCommitTest`, `MetricsEmittedTest`, `OctaneContextBleedTest` |

## Query-count assertions

`DB::listen` counters assert the statement budgets: recording (≤ 3), claim (PostgreSQL 1 statement inside a transaction; MySQL 3), healthy-path T4 (UPDATE delivery + INSERT attempt + SELECT FOR UPDATE message + SELECT counts + UPDATE message, or fewer when the message settles to unchanged), and zero breaker writes when the endpoint is healthy.
