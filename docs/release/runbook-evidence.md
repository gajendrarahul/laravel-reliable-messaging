# Runbook evidence (S18)

Success criterion S18: every procedure of the [operational runbook](operational-runbook.md) has been executed, and
the evidence is recorded. Each one below is executed by an automated test on both engines (PostgreSQL and
MySQL), so the evidence is repeatable and fails if the runbook and the commands drift apart. Run any of them with
`LRM_TEST_DATABASES=pgsql18,mysql84 vendor/bin/phpunit --filter <TestClass>`.

What is **not** evidence: no procedure was rehearsed against a production-like cluster, with a real supervisor
or a real failover. Section 4.4 is simulated by killing the connection, not by promoting a replica.

| Runbook | Procedure | Executed by | Notes |
|---|---|---|---|
| 1 | Workers stop on SIGTERM after the current delivery; recycle on `--max-time` / `--memory` | `WorkerSignalTest`, `StopConditionsTest` | |
| 1 | `outbox:recover-expired --all-tenants` every minute | `RecoverExpiredCommandTest`, `SeparateDbWorkerTest::test_the_recovery_command_covers_every_tenant_database` | |
| 1 | `outbox:prune` hourly | `PruneTest`, `BulkCommandScopeTest` | |
| 1 | Capability refused: exit 3 on a database that cannot be used | `UnsupportedDatabaseExitCodeTest`, `MissingClaimIndexRefusalTest`, `CapabilityDetectionTest` | |
| 1 | Separate tenancy: only migrated tenants are served | `SeparateDbWorkerTest`, `SeparateDbOperatorCommandsTest` | |
| 2 | Backlog age high: `outbox:status`, health | `StatusCommandTest`, `HealthCommandTest::test_the_backlog_age_gives_warning_then_critical` | |
| 2 | Expired leases piling up, then recovered by hand | `AllWorkersDownTest` (FI-9): every worker killed, only the scheduler runs, health WARNING appears and clears | |
| 2 | Dead letters increasing; circuit open | `HealthCommandTest::test_dead_letters_and_open_circuits_warn_by_their_limits`, `CircuitOpenDefersTest`, `CircuitOpensAfterThresholdTest` | |
| 2 | Stale results discarded | `StaleWorkerTest`, `MetricsEmittedTest` | |
| 2 | Inbox 401 spike | `InboxIngestTest`, `InboxMetricsTest` | |
| 3 | Triage by failure code | `PermanentImmediateDeadLetterTest`, `DeadLetterListPaginationTest` | |
| 3 | Replay, and "Replaying a large backlog" steps 1 to 5 in order | `RunbookReplayRehearsalTest` (`--dry-run`, `--limit`, `--spread`, repeat until nothing matches), `ReplaySpreadTest`, `ReplayAuditTest`, `ReplayConcurrencyTest`, `CrashDuringReplayTest` | Found while rehearsing: the command asks "Replay them?" and answers no by default. The runbook now says so, and to use `--force` in a script. |
| 4.1 | Rotate an endpoint secret, both signatures for the overlap | `RotationDualSignatureTest`, `EndpointCrudAuditTest` | |
| 4.2 | Rotate `APP_KEY` with `APP_PREVIOUS_KEYS`; health `secrets.decryptable` | `SecretAtRestTest`, `HealthCommandTest::test_secrets_that_cannot_be_decrypted_are_critical_without_showing_them` | |
| 4.3 | Drain before maintenance: status shows pending 0, SIGTERM | `WorkerSignalTest`, `StatusCommandTest` | |
| 4.4 | Database failover: workers reconnect, recovery speeds it up | `LostConnectionDuringClaimTest`, `AllWorkersDownTest` | The failover itself is simulated by a lost connection. |
| 4.5 | Disable an endpoint temporarily: deferred every 300 s, no attempt used | `SettleTest::test_a_delivery_for_a_disabled_endpoint_waits_without_using_an_attempt` | |
| 4.6 | Tenant deprovisioning: a tenant that is gone is skipped, the others are served | `SeparateDbWorkerTest`, `TenantDatabaseDroppedMidRunTest` (FI-11) | |
| 4.7 | Recovering from a bad deploy that crashed workers | `WorkerCrashTest`, `ChaosTest` (FI-10), `AllWorkersDownTest` | |

## Longer runs

| Run | Command | Result |
|---|---|---|
| Chaos (S2, FI-10): workers killed with SIGKILL for 15 minutes, both engines | `scripts/chaos.sh 900` | 2026-12-15: passed on PostgreSQL 18 (15:12, 92,479 assertions) and MySQL 8.4 (15:15, 92,099 assertions) |
| Deadlock soak (C7): ten minutes, both engines | `LRM_TEST_SOAK_SECONDS=600 vendor/bin/phpunit tests/Concurrency/DeadlockSoakTest.php` | 2026-12-15: passed on both engines (28 minutes with the drain, 4,852 assertions); the server's deadlock counter did not move. See the Phase 11 report for the deadlock this soak first found |
