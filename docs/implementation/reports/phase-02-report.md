# Phase 02 Report

## Completed functionality
- **Recording:** `Messaging::record()` stores a message in the transaction already open on the resolved connection, and refuses to run without one.
- **Event contract:** `OutboxableEvent`, the `RecordsAsOutboxEvent` trait, `RecordOptions`, `RecordedMessage`. Every field is validated before any SQL runs, so a bad event never aborts the host's transaction.
- **Serialization:** canonical JSON payload (depth 64, size limit), SHA-256 hash, and the envelope with golden files.
- **Idempotency:** the same key and payload returns the first message; the same key with a different payload throws `IdempotencyConflict`. Neither path raises an SQL error.
- **After commit:** `MessageRecorded` and the wake-up signal fire only when the recording connection's outermost transaction commits.
- **Facade:** `record`, `transaction`, `withContext`, `context`.
- **Seam for P3:** `EmptyDeliveryPlanner`, so every message is stored as `no_destinations`.

## Files created / modified
Created: `src/Application/Recording/**`, `src/Domain/Message/**`, `src/Domain/Delivery/DeliveryPlan.php`, `src/Domain/Shared/{BoundedText,EventType,MessageId}.php`, recording exceptions, `src/Contracts/{OutboxableEvent,OutboxRecorder,MessageRepository,MessageSerializer,DeliveryPlanner,WakeupNotifier,HostTransaction}.php`, `src/Events/Outbox/MessageRecorded.php`, `src/Support/RecordsAsOutboxEvent.php`, `src/Infrastructure/{Serialization,Wakeup}/**`, `src/Infrastructure/Database/{DbHostTransaction.php,Repositories/DbMessageRepository.php}`, `src/Laravel/{MessagingManager.php,Facades/Messaging.php}`, the tests below.
Modified: SQL dialects (timestamps, returning clause, locking read, expression columns), `ConfigValidator` and `Settings` (producer, payload and metadata limits, tenant id in envelope), service provider, `deptrac.layers.yaml`, README, CHANGELOG, contracts, consistency review, open decisions.

## Database changes
None.

## Tests executed and results
| Run | Result |
|---|---|
| PHP 8.6, Laravel 13, `pgsql15,pgsql18,mysql84,mysql9` | 431 tests, 3768 assertions, 0 skipped; Pint, PHPStan level 9 and deptrac clean |
| Local replay of the CI push matrix: PHP 8.3 and 8.5 × Laravel 12.77.0 and 13.46.0 × `pgsql18`, `mysql84` | 8 of 8 pass, 235 tests each (on `pgsql18` the MySQL-only read-only test is skipped) |
| PHP 8.3, Laravel 12 and 13: Pint, PHPStan, deptrac | clean |

Two tests were checked against the fault they guard: without the locking read, the MySQL snapshot test fails; with Laravel's plain `afterCommit()`, the two-connection tests fail on both engines.

## Acceptance criteria
| Criterion | Evidence |
|---|---|
| Atomicity on both engines | `RollbackTest`, `RecordInsideTransactionTest` |
| Refuses to run outside a transaction | `RecordWithoutTransactionThrowsTest`, `RecordWrongConnectionThrowsTest` |
| A PostgreSQL duplicate never raises an SQL error in the host transaction | `IdempotentRecordingTest`, `MessageRepositoryTest` |
| 1 INSERT, plus 1 SELECT on a duplicate | `IdempotentRecordingTest::test_the_statement_count_stays_within_budget`. **Met on PostgreSQL only:** MySQL also needs the SELECT for a new message that has a key (I-20) |
| Documented example compiles | `PublicApiExampleTest` runs it |

All tests named in phase-02 §11–13 exist, including `ConcurrentIdempotentRecordingTest` (20 processes, 1 row).

## Deviations and decisions
consistency-review I-19…I-23; open-decisions OD-14 (decided by implementer: where `tenant_id` sits in the envelope).

## Known issues and risks
- Nothing is delivered yet. Messages recorded with this version are stored as `no_destinations` and will not be sent once delivery exists.
- If both the business connection and the LRM connection have a transaction open, LRM cannot tell that they differ (documented in connection-management).
- In a host test using Laravel's `RefreshDatabase`, `record()` without a transaction does not throw, because the test's own transaction is open. No test covers that trait.
- Mutation testing was not run for this phase.

## Remaining work for later phases
Endpoints, delivery planning and deliveries (P3), claiming and Redis wake-up (P4).

## Ready for review: yes
