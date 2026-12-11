# Phase 04 Report

## Completed functionality
- **Claiming:** `SKIP LOCKED` claim strategies for PostgreSQL and MySQL, chosen by capability check. No fallback.
- **Attempts:** begin-attempt, complete, release, defer and cancel, each conditional on the lease token. An attempt is counted only when it begins, never at claim time.
- **Pipeline:** load → endpoint gate → begin attempt → send → complete. Nothing is sent inside a transaction. An archived endpoint's delivery is cancelled, a disabled one is deferred. An internal error becomes a failed attempt.
- **Recovery:** expired leases are released (never started) or recorded as `abandoned` and retried or dead-lettered, followed by the settle sweep.
- **Worker:** `outbox:work` with adaptive sleep, stop conditions, SIGTERM/SIGINT handling, reconnect with backoff, and all three tenancy modes (tenant filters and shards).
- **Commands:** `outbox:work` and `outbox:recover-expired` (with dry run, JSON and audit).
- **Wake-up:** optional Redis notifier that falls back to polling.
- **Retry:** `RetryPolicy` contract and an interim fixed-delay policy.
- **Testing:** `FakeTransport`, and a multi-process harness.

## Files created / modified
Created: `src/Application/{Dispatch,Pipeline,Retry}/**` (`TenantIterator` moved into `Dispatch`), `src/Contracts/{AttemptRepository,ClaimStrategyFactory,MessageClaimStrategy,RetryPolicy,TransportDriver,WorkerDatabase}.php`, `src/Contracts/Tenancy/TenantActivation.php`, attempt, claim and lease values in `src/Domain/{Delivery,Message,Retry,Shared,Transport}`, `src/Events/Outbox/{DeliveryLeaseExpired,StaleLeaseResultDiscarded}.php`, `src/Events/Worker/**`, `src/Infrastructure/Database/{Claiming/**,DbWorkerDatabase.php,Repositories/DbAttemptRepository.php}`, `src/Infrastructure/Redis/**`, `src/Laravel/Console/**`, `src/Testing/FakeTransport.php`, the tests below.

Modified: delivery and message repositories, SQL dialects, `WakeupNotifier` and `NullWakeupNotifier`, `DeliveryCancelled`, `TenantScope`, `ConfigValidator`, `Settings`, service provider, test support, `ArchiveDuringRecordingTest`, `docker-compose.test.yml` (Redis), CI workflow (Redis), `composer.json` (the `test` script has no process timeout), README, CHANGELOG, and the contracts, events, commands, logging, component design, consistency review and open decisions docs.

## Database changes
None.

## Tests executed and results
PHP 8.4.20, Laravel 13, Redis 8.

| Run | Result |
|---|---|
| `LRM_TEST_REDIS_PORT=63790 LRM_TEST_DATABASES=pgsql15,pgsql18,mysql84,mysql9 composer ci` | 952 tests, 25710 assertions, 0 failures; Pint, PHPStan level 9 and deptrac clean |
| Tests per server in that run | `pgsql15` 169, `pgsql18` 169, `mysql84` 170, `mysql9` 170; 274 need no database |
| Laravel 12.77.0 (scratch copy), `pgsql18,mysql84` | 613 tests pass |
| PHP 8.3.37, `php -l` on `src` and `tests` | 326 files, no syntax errors |
| Concurrency and Failure suites, three times in a row, `pgsql18,mysql84` | all pass |
| `ClaimExplainTest` with `LRM_EXPLAIN_ROWS=1000000`, `pgsql18` and `mysql84` | pass |

One earlier four-server run ended with 3 errors during database setup. It started right after a run that Composer's 300 s timeout had killed part-way. The messages were not captured; leftover locks from the killed run are the likely cause. The two full runs after it passed.

**Not run:** the test suite on PHP 8.3 or 8.5 (syntax check only on 8.3), and CI itself, since nothing is pushed. Mutation testing with Infection was not run.

## Acceptance criteria

### C1–C5 on both engines

| Invariant | Test | Break-it check |
|---|---|---|
| C1: a delivery is claimed by one worker at a time | `ClaimExclusivityTest` (8 processes, 2000 deliveries), `NoBlockingTest` | Without the row locks (and on MySQL the status guard): 5950 claims on PostgreSQL and 9150 on MySQL instead of 2000. Test fails. |
| C2: no network I/O while a row lock is held | `CompleteTest::test_nothing_is_sent_inside_a_transaction` | not required |
| C3: a worker that lost its lease changes nothing | `StaleWorkerTest` | Without the `lease_token` condition in `complete()`: test fails on both engines. |
| C4: each attempt is recorded once | `AbandonedAttemptTest` (`kill -9`), `RecoveryVsCompletionTest` | not required |
| C5: sibling completions settle their message | `SettleRaceTest` (50 messages × 50 endpoints, 10 processes) | Without `FOR UPDATE` in settle: 44 of 50 messages completed on PostgreSQL, 46 on MySQL. Test fails. |

### Other criteria

| Criterion | Evidence |
|---|---|
| The claim uses its index on both engines | `ClaimExplainTest`, also at 1,000,000 delivered rows |
| No transport call inside an open transaction | `CompleteTest::test_nothing_is_sent_inside_a_transaction` |
| Graceful shutdown uses no attempts for unstarted items | `GracefulShutdownTest` (real SIGTERM to the command: 1 delivered, 9 released with `attempt_count` 0, exit 0), `WorkerSignalTest` |

Failpoints: FI-1 and FI-3 in `WorkerCrashTest`, FI-4 in `LostConnectionDuringClaimTest`. All tests named in phase-04 §11–13 exist.

## Deviations and decisions
consistency-review I-29…I-41; open-decisions OD-16 (`outbox:work` refuses to start without a transport) and OD-17 (worker behaviour the docs leave open), both decided by the implementer and awaiting review.

The ones most worth a look:
- Cancelling deliveries of archived endpoints was assigned to P5 and is done here (I-34, closes I-27).
- `ClaimExplainTest` seeds 20,000 rows by default, not 1,000,000 (I-36).
- No `Failpoint::hit()` calls in `src/` (I-38).
- The settle sweep runs every recovery cycle; "every 10th on very large tables" is not implemented (I-39).

## Known issues and risks
- **Nothing can be sent yet.** `outbox:work` exits 2 until P5 provides an HTTP transport.
- Until P5, every non-2xx result is treated as transient, and retries use one fixed delay until P6.
- Without `pcntl`, a signal kills the worker. Deliveries are still recovered, but rolling restarts need `--max-time`.
- An idle worker starts listening on Redis after about 750 ms, because shorter waits just sleep (I-40).
- Log lines do not yet carry all the standard context keys (I-41).
- The multi-process tests depend on timing. `NoBlockingTest` allows 200 ms for a claim, and `RecoveryVsCompletionTest` needs both sides to win at least once. Neither failed in the runs above, but a slow CI runner could trip them.
- The four-server run now takes about 5 minutes; `SettleRaceTest` is the largest single cost.
- Throughput has not been measured (P11).

## Remaining work for later phases
HTTP transport, signing and failure classification (P5); exponential backoff, dead-letter commands and the remaining delivery events (P6); inbox claiming (P8); circuit breaker (P9); standard log context (P10).

## Ready for review: yes
