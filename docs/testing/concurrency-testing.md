# Concurrency Testing

## Harness

`tests/Support/worker.php` boots Testbench with the engine's connection and runs one of several roles, chosen by argv: `claim-loop`, `deliver-loop`, `recover-loop`, `record-loop`, `ingest-loop`, `probe-acquire`. Processes are started with `proc_open`. They wait on a barrier file (they poll for its existence) so that they start simultaneously, and they write a JSON result file. The parent asserts on the database state and the result files. Time limits: 60 s for PR runs, 15 min for nightly runs.

## Test catalog

| Test | Processes | Scenario | Assertion | Mutation check |
|---|---|---|---|---|
| `ClaimExclusivityTest` (C1) | 8 × `claim-loop` | 2,000 pending deliveries. Each process claims batches and records `(id, token)`. | Every id appears exactly once per lease token generation. The union equals the set. | Remove `SKIP LOCKED` / `FOR UPDATE` → duplicates detected |
| `NoBlockingTest` | 2 | Process A claims and holds its claim transaction open for 5 s (test hook). B claims. | B returns within 200 ms with different rows | n/a |
| `StaleWorkerTest` (C3) | 2 + main | A claims and begins; main expires the lease; B recovers and re-claims; A completes. | A's T4 affects 0 rows. The final state is from B only. There is one attempt row per number. | Remove the token guard → the test fails |
| `AbandonedAttemptTest` (C4) | 1 + kill | A begins, then `kill -9` during the receiver's delay | Recovery inserts `abandoned` #n. The retry gets #n+1. No gaps or duplicates. | n/a |
| `SettleRaceTest` (C5) | 10 × `deliver-loop` | A message fanned out to 50 endpoints, all returning 200 | Message `completed` 100% over 50 repetitions | Remove `FOR UPDATE` in settle → it eventually fails (nightly) |
| `ProbeExclusivityTest` (C6) | 16 × `probe-acquire` | Open circuit past `next_probe_at` | Exactly one AllowProbe | Remove the state guard → multiple probes |
| `DeadlockSoakTest` (C7) | 12 mixed roles | 10 minutes (`LRM_TEST_SOAK_SECONDS=600`; 25 s by default) of record + deliver + recover + replay | Deadlock counter delta = 0 (`pg_stat_database.deadlocks`; `lock_deadlocks` in `information_schema.innodb_metrics`, which needs the PROCESS privilege; `Innodb_deadlocks` is not a status variable in MySQL 8.4) | n/a |
| `ConcurrentIdempotentRecordingTest` | 20 × `record-loop` | Same key | 1 row. The others report duplicate. | n/a |
| `InboxDedupConcurrencyTest` | 50 × `ingest-loop` (HTTP) | Same signed request | 1 row, `duplicate_count = 49`, all 202 | n/a |
| `RecoveryVsCompletionTest` | 2 | A in T4 holding the row lock just after its lease expired; R recovers | R skips the row (SKIP LOCKED) and A commits `delivered` | n/a |
| `GracefulShutdownTest` | 1 + SIGTERM | Worker with a batch of 10 and a slow receiver | The in-progress item completes. The other 9 are released with `attempt_count` unchanged. Exit 0. | n/a |

## Flakiness policy

Concurrency tests must be deterministic in their **assertions**, even though scheduling varies. Never assert timing except in `NoBlockingTest`, which has a generous margin. A flaky concurrency test is treated as a potential correctness bug, not retried silently: CI does not retry it, and an issue is filed with the seed and logs.
