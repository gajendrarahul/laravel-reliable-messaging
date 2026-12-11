# Phase 6 report: retries and dead letters

Date: 2026-12-11.

> **This build is still not releasable.** The check that stops requests to internal addresses (SSRF) is the interim one from Phase 5 until P7b.

## Completed functionality

**Retries**

- Exponential backoff with full jitter (by default: ceilings of 5 s doubling to 1 h, 12 attempts). Lease recovery uses the same policy.
- A receiver's `Retry-After` lengthens the wait, up to `retry.retry_after_max_seconds`.
- `retry.status_overrides` changes what an HTTP status means. A refused credential or a redirect cannot be made retryable.
- The attempt limit and the "only transient failures retry" rule hold even for a host's own retry policy.

**Dead letters**

- `Messaging::deadLetters()` lists them with filters and cursor pagination, shows the attempt history, replays them and discards them. The payload is only returned by its own call.
- Replay keeps every attempt, carries the numbering on, grants a new attempt budget, and can stagger the deliveries over time. Every replay and discard needs a reason and is audited in the same transaction.

**Commands**

| Command | Does |
|---|---|
| `outbox:retry-dead-letters` | Sends dead letters again |
| `outbox:discard-dead-letters` | Cancels them for good |
| `outbox:prune` | Deletes old finished messages in chunks; old dead letters only with `--include-dead-letters` and an age |

The first two show what they selected and ask before changing it. All three require a tenant choice in shared and separate mode.

**Events:** `DeliveryRetryScheduled`, `DeliveryDeadLettered`, `DeliveryReplayed`, `MessageCompleted` and `MessageDeadLettered`, after commit. `DeliveryCancelled` now also fires for a discarded dead letter.

## Files created / modified

| Area | Created | Modified |
|---|---|---|
| Domain | `DeadLetter/` (filter, cursor, views, results, spread), `Message/Settlement`, `Retention/PruneCounts` | `Transport/ResponseClassifier` |
| Contracts and events | `RandomSource`, five events | `DeliveryRepository`, `MessageRepository`, `AttemptRepository` |
| Application | `Retry/ExponentialJitterRetryPolicy`, `DeadLetters/DeadLetterManager`, `Retention/` (pruner), `Operations/DatabaseScopes`, `SettlementEvents` | `AttemptCompletion`, `LeaseRecovery`, `EndpointGate`, `EndpointManager`, `FixedDelayRetryPolicy` (comment) |
| Infrastructure | `Random/SecureRandomSource` | delivery, message and attempt repositories |
| Laravel and Testing | three commands and their shared code, `Testing/SeededRandomSource` | service provider, `Settings`, `ConfigValidator`, `MessagingManager`, `Messaging` facade |
| Tests | 5 unit, 13 integration, 1 concurrency and 3 failure test files; 3 support files | `CompleteTest`, `DeliveryRepositoryTest`, `RecoveryDecisionTest`, the child-process harness |

Docs updated: contracts, facade-design, event-contracts, artisan-commands, dead-letter-management, operational-runbook, consistency-review, open-decisions, README, CHANGELOG.

## Database changes

None. Existing columns are now used by replay and discard (`replay_count`, `cancelled_at`).

## Tests executed and results

PHP 8.4.20, Laravel 13, Redis 8, Toxiproxy 2.12.0.

| Run | Result |
|---|---|
| `LRM_TEST_TOXIPROXY_PORT=8474 LRM_TEST_REDIS_PORT=63790 LRM_TEST_DATABASES=pgsql15,pgsql18,mysql84,mysql9 composer ci` | 1717 tests, 61116 assertions, 0 failures; Pint, PHPStan level 9 and deptrac clean |
| Tests per server in that run | `pgsql15` 279, `pgsql18` 279, `mysql84` 280, `mysql9` 280; 599 need no database |
| Lowest dependencies with Laravel 12.77.0, Guzzle 7.17.4 and PHPUnit 11.5.50 (scratch copy), `pgsql18,mysql84` | 1142 tests, 36447 assertions, 0 failures; PHPStan clean |
| PHP 8.3.37, `php -l` on `src`, `tests`, `config` and `database` | 453 files, no syntax errors |
| Concurrency and Failure suites, three times in a row, `pgsql18,mysql84` | 50 tests, all pass each time |

Failures seen on the way, all fixed before the runs above:

- The first run of the old tests after the change: 1005 tests, 5 errors and 2 failures. `RecoveryDecisionTest` still stubbed the old return type of `settle()` (`Method settle may not return value of type …\MessageStatus`), and `CompleteTest` expected the old fixed delay (`Failed asserting that 1.0 is identical to 5.0`).
- The first full `composer ci` stopped at PHPStan with 3 findings in new test files.

**Not run:** the whole suite on PHP 8.3 or 8.5, CI on GitHub (nothing is pushed), and mutation testing with Infection.

## Acceptance criteria

| Criterion | Evidence |
|---|---|
| The retry distribution is within tolerance | `ExponentialJitterRetryPolicyTest::test_the_waits_are_spread_evenly`: 100,000 samples at attempt 5, mean 40 ± 1 s, chi-square within bounds |
| No delivery exceeds max attempts in the chaos-lite run | `FlappingEndpointTest`: 60 deliveries against random successes, 503s, 429s and network failures; all end delivered or dead-lettered, none over 4 attempts, one request per recorded attempt |
| Replay never deletes or renumbers attempts | `ReplayPreservesHistoryTest`: the attempt rows are identical after replay, and the next one is number 3 |
| Prune never deletes a non-terminal row | `PruneTest` counts pending and in-flight deliveries before and after every run, including a dead-lettered message that has one waiting |
| A crash mid-replay leaves the whole batch or nothing (§13) | `CrashDuringReplayTest`: killed during the second batch; exactly 100 replayed, with 100 audit rows |
| An interrupted prune leaves no orphans (§13) | `CrashDuringPruneTest`: killed after deleting a chunk's deliveries; that chunk is back whole |
| Two replays of the same set have one effect | `ReplayConcurrencyTest`: three processes, 300 dead letters, each replayed once |
| Replay needs a reason and records the actor (§14) | `ReplayAuditTest`, `BulkCommandScopeTest` |
| The payload is separate from the views (§14) | `DeadLetterListPaginationTest` |
| Pruning cannot erase the audit trail (§14) | `PruneTest::test_the_audit_log_is_never_pruned` |
| Commands default to the safe behaviour (§20) | `BulkCommandScopeTest`: refused without a tenant or reason, asks before changing |

## Deviations and decisions

Findings I-50 to I-55 in [consistency-review](../../architecture/consistency-review.md):

- **I-50 to I-52:** internal repository contracts changed or grew, because the documented signatures could not support pagination, the settlement events, or pruning by tenant.
- **I-53:** `DeliveryDeadLettered.reasonCode` says why there are no more attempts (`attempts_exhausted`, `not_retryable`). The failure code is on `DeliveryAttemptFailed`.

New choices for review: **OD-19**. The one most likely to matter: replay skips dead letters of an archived endpoint, since nothing can be sent to it.

## Known issues and risks

1. **Interim SSRF guard. Do not release before P7b.** Signing with the previous secret during a rotation is also still missing.
2. A large replay can overload a receiver that has just recovered. There is no circuit breaker until P9; use `--spread` (see the runbook).
3. Dead letters stay until someone replays or discards them, or runs `outbox:prune --include-dead-letters`.
4. Listing and pruning dead letters have not been measured on large tables. Pruning them filters on `updated_at`, which no index covers beyond the message status. For P11.
5. A prune run can finish early if a replay or a second prune takes rows out of a chunk. The next run continues.
6. A delivery dead-lettered by lease recovery raises the event but writes no `messaging.delivery.dead_lettered` log line.
7. `--endpoint` with a name that does not exist reports "No dead letters match", not an error.

## Remaining work for later phases

- **P7:** `SsrfGuard`, dual signatures during rotation, the full redactor, published signature vectors, inbound verification.
- **P8:** the inbox, including its dead letters and `inbox:prune`.
- **P9:** the circuit breaker, `outbox:status`, and the deferral age limit if OD-04 is accepted.
- **P10:** metrics and the standard log context keys.

## Ready for review: yes
