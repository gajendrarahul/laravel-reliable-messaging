# Phase 8 Report: the inbox

Date: 2026-12-13. Approved by the maintainer and committed as seven commits (five features, one test, one docs; pushed, CI passed on `0efeb79`). Each passed pint, PHPStan, deptrac and PHPUnit (`pgsql18`, `mysql84`) on its own.

## Completed functionality

**Receiving** (`InboxIngestor`, `InboxController`, `LimitInboxBody`)

- A route `POST {prefix}[/{tenant}]/{source}`, registered only when `inbox.sources` is not empty and `inbox.route.enabled` is true, with the body-limit middleware first. The order of checks: size (413), `Content-Type: application/json` (415), source (404), tenant from routing data only (404), signature (401, generic), JSON object and UTF-8 (400), idempotency key (400), the ingest upsert (T7), then 202. The 202 is sent only after the commit; any failure of T7 gives 503 with `Retry-After: 30` and nothing is acknowledged. Answers are `Cache-Control: no-store`. See I-67 for the one deviation from `inbox-api.md`.
- A duplicate key gets 202 `duplicate` and bumps `duplicate_count`; a different body under the same key is not stored and is logged as `duplicate_payload_mismatch` (never the body). Headers are stored through an allowlist and the redactor.
- Events are published by the ingestor after the commit; a listener that throws cannot change the answer.
- Boot checks: a source with no secrets stops the boot when the default `InboundSecretProvider` is in use; incomplete sources stop it too.

**Processing** (`InboxWorker`, `InboxProcessorRunner`, `ProcessorRegistry`, `ProcessorOutcomeClassifier`)

- The worker mirrors `OutboxWorker`: recovery, `claimInbox`, `InboxProcessorRunner::process`, unstarted claims handed back on a stop, tenant backoff, `--source` filtering.
- T8: `beginAttempt` (the run is counted), then one transaction that locks the row (`FOR UPDATE`, lease guard), runs a fresh processor inside `MessageContextStack` (causation = the inbox id), marks the message processed and writes the attempt. T9 handles failures in a second transaction. A late worker whose lease was taken gets `Lost` and never calls the processor.
- A processor that leaves a transaction open or closes the given one is detected by comparing transaction levels, rolled back with `rollBackAll`, and dead-lettered as `transaction_leak`.
- Classification: `PermanentProcessingFailure` and `InvalidPayload` dead-letter at once; a deadlock (40001, 40P01, MySQL 1213) is a retry with `db_deadlock`; everything else retries as `processor_exception`. No processor: dead letter `no_processor`, or `skipped` with the `skip` policy.
- `InboxLeaseRecovery` takes back expired claims (dry run, audit, an `Abandoned` attempt with `lease_expired`). A live slow processor is never taken from: its row lock makes recovery skip the row; it logs `lease_exceeded` and still commits.
- The SQL of claiming and of recovery is shared with the outbox (`claimRows()`, `selectExpired()`); the outbox tests did not change.

**Operating**

- `inbox:work`, `inbox:retry-dead-letters`, `inbox:discard-dead-letters`, `inbox:prune` and `outbox:recover-expired --target=outbox|inbox|all`. `InboxDeadLetterManager` and `InboxPruner` hold the logic. Retry and discard need `--reason`, show what is selected, ask first unless `--force`, and write the audit log.
- `Testing\InboxRequestFactory` signs requests for host tests.

## Files created / modified

| Area | Created | Modified |
|---|---|---|
| Domain | `Inbox/*` (24 types: definitions, keys, messages, completions, dead letters, failures), exceptions `InboxException`, `PermanentProcessingFailure`, `InvalidPayload`, `ProcessorBrokeTransaction` | `Delivery/ClaimRequest` (sources) |
| Contracts | `InboxProcessor`, `InboxRepository`, `DeadlockDetector` | `MessageClaimStrategy`, `HostTransaction` |
| Application | `Inbox/*` (ingestor, response, runner, worker, recovery, registry, classifier, dead-letter manager, pruner, reports) | `Dispatch/{RecoveryRunner,WorkerOptions}` |
| Infrastructure | `Database/Repositories/DbInboxRepository`, `Database/DbDeadlockDetector` | the three claim strategies, `DbHostTransaction`, `ConfigInboundSecretProvider`, `SingleTenantResolver` |
| Integration | `Laravel/Http/{InboxController,Middleware/LimitInboxBody}`, five `inbox:*` commands, `Events/Inbox/*` (8), `Testing/{InboxRequestFactory,SignedInboxRequest}` | `Laravel/{Settings,ConfigValidator,ReliableMessagingServiceProvider}`, `Console/RecoverExpiredCommand` |
| Tests | 14 new test classes (below), `Support/{InboxTestCase,InboxHttpTestCase,InboxRoles}`, `Support/Inbox/*`, `worker.php` roles | `InboundSecretProviderTest`, `RecoverExpiredCommandTest` |
| Docs | this report | `status`, `artisan-commands`, `consistency-review` (I-66 to I-70), `open-decisions` (OD-21), `CHANGELOG` |

## Database changes

None. The inbox tables came with the Phase 1 migrations.

## Tests executed and results

| Command | Result |
|---|---|
| `composer ci` (PHP 8.4.20, `pgsql18`, `mysql84`, toxiproxy and Redis running) | pint, PHPStan level 9, deptrac (0 violations): clean. PHPUnit: **OK (2074 tests, 62884 assertions)**, none skipped. It was 1775 at the end of Phase 7 and 1856 before this session's slice. |
| PHP 8.3.37 (Docker, fresh `composer update --prefer-stable`, same databases) | 2074 tests, 62903 assertions, **2 failures**: the known `TimeoutTest::test_a_connection_that_never_completes_ends_at_the_connect_timeout` (libcurl, listed in `status.md`; unrelated to this phase). Everything else passes. |
| Not run locally | PHP 8.5, `pgsql15` and `mysql9`. After the push, CI passed on PHP 8.3 and 8.5 with `pgsql18` and `mysql84`; that run had no `pgsql15` or `mysql9` jobs. |

New test classes: unit `SourceDefinitionValidationTest`, `IdempotencyKeyDerivationTest`, `EventTypeExtractionTest`, `ConfigValidatorInboxTest`, `ProcessorRegistryTest`, `ProcessorOutcomeClassifierTest`; integration `InboxIngestRepositoryTest`, `InboxClaimTest`, `InboxRepositoryTest`, `InboxProcessingTransactionTest`, `InboxStaleLeaseTest`, `InboxIngestTest`, `InboxWorkerTest`, `InboxCommandsTest`, `InboundTenantSpoofTest`, `InboxFailpointTest`, `ProcessorOutboxChainingTest`, and four boot tests in `InboundSecretProviderTest`; `Concurrency/InboxDedupConcurrencyTest`, `Concurrency/InboxLiveSlowProcessorTest`; `Failure/InboxCrashTest`; `Security/InboundCanarySecretTest`.

## Acceptance criteria

| Criterion | Evidence |
|---|---|
| 202 only after commit (failpoint between commit and response) | `InboxFailpointTest` (FI-7): the failpoint after the commit gives 500, the message is stored, the sender's retry gets 202 `duplicate`, and the processor runs once. `InboxIngestTest` has the 503 case with the database down. |
| Effective-once effects under kill -9 (FI-6) | `InboxCrashTest`: a worker is killed after the processor's write; the order is absent, the message is `processing` with no attempt row; recovery records `abandoned`, a second worker processes it; exactly one order and attempts `abandoned, processed`. |
| 50 concurrent duplicates give one row | `InboxDedupConcurrencyTest`: 50 processes, one `accepted`, 49 `duplicate`, one row, `duplicate_count` 49, one id in every answer. |
| No processor call without a valid lease | `InboxStaleLeaseTest` (a late worker and a lease lost between begin and lock never call the processor); `InboxLiveSlowProcessorTest` (recovery and a second worker leave a live processor alone, and it still commits). |
| Every row of the response table | `InboxIngestTest` (34 cases). |
| Tenant only from routing data | `InboundTenantSpoofTest`: body, headers and query claiming another tenant change nothing; an unknown route tenant is 404 and stores nothing. |
| Secrets appear nowhere | `InboundCanarySecretTest`: logs, events, answers to the sender and every database row, after good, rotated, bad, stale and failed flows. |

## Deviations and decisions

- OD-21 (a to o): source and processor details the docs leave open (no default idempotency strategy, `InvalidPayload`, `transaction_leak` and `no_processor` dead-letter at once, tenant resolver, prune and dead-letter command behaviour, `--source`).
- I-66 (claim code shared), I-67 (JSON parsed after verification), I-68 (`RecoveryRunner` takes a closure; `--json` gains `targets`), I-69 (a duplicate is 202, so tests read the body), I-70 (`messaging.inbox.lease_exceeded`).

## Known issues and risks

- `TimeoutTest` fails on PHP 8.3 with a new libcurl (known, not fixed, see `status.md`).
- `InboundRequestFactoryTest` as a separate unit test was not written; the factory is exercised by every HTTP test and by the canary test. `InboxBodyLimitTest`, `InboxDedupTest`, `InboxDuplicatePayloadMismatchTest`, `InboxUnhandledPolicyTest`, `InboxPruneTest`, `InboxDbUnavailable503Test` and `TransactionLeakTest` exist as cases inside `InboxIngestTest`, `InboxProcessingTransactionTest`, `InboxRepositoryTest` and `InboxCommandsTest` rather than as separate classes.
- A processor that opens its own outer transaction on the same connection is detected (leak check) and dead-lettered, not prevented. A long processor holds locks on its inbox row, and on host rows it writes.
- `InboxIngestor` has a constructor argument (`afterCommit`) that only tests use.
- The 503 `Retry-After` is fixed at 30 seconds.

## Remaining work for later phases

- P10: health checks for the inbox (dead-letter count, oldest pending, expired leases), metrics.

## Ready for review: yes
