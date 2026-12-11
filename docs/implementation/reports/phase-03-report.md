# Phase 03 Report

## Completed functionality
- **Endpoints:** `Messaging::endpoints()` with `create`, `update`, `enable`, `disable`, `archive`, `rotateSecret`, `find` and `list`. Each change runs in its own transaction with an audit row, increments `config_version`, and raises `EndpointChanged` after commit.
- **Secrets:** generated or supplied by the host, encrypted before they are stored, returned once, and redacted when dumped or JSON-encoded.
- **Validation:** name, URL (scheme and port), event type patterns, timeouts against the lease, and max attempts.
- **Planning:** `record()` stores one delivery per subscribed endpoint of the tenant, in the same transaction as the message. Disabled endpoints are planned, archived ones are not.
- **Archiving:** cancels pending deliveries, updates the status of the affected messages, and raises `DeliveryCancelled`.

## Files created / modified
Created: `src/Application/Endpoints/**`, `src/Application/Recording/DbDeliveryPlanner.php`, `src/Domain/{Audit,Endpoint,Security}/**`, `src/Domain/Delivery/{CancelledDelivery,DeliveryStatus,PlannedDelivery,Subscription,SubscriptionMatcher}.php`, `src/Domain/Message/MessageSettlement.php`, `src/Domain/Shared/{DeliveryId,EndpointId}.php`, endpoint and secret exceptions, `src/Contracts/{AuditLog,DeliveryRepository,EndpointRepository,SecretCipher,SecretGenerator}.php`, `src/Events/{Endpoint/EndpointChanged,Outbox/DeliveryCancelled}.php`, `src/Infrastructure/Security/**`, `src/Infrastructure/Database/Repositories/{DbAuditLog,DbDeliveryRepository,DbEndpointRepository,ReadsRows}.php`, the tests below.
Modified: `DbOutboxRecorder`, `DeliveryPlan`, `DbMessageRepository` (`settle`), SQL dialect, `ConfigValidator` and `Settings`, `MessagingManager` and facade, service provider, worker test support, README, CHANGELOG, public API, contracts, consistency review, open decisions.
Removed: `EmptyDeliveryPlanner`.

## Database changes
None.

## Tests executed and results
| Run | Result |
|---|---|
| PHP 8.6, Laravel 13, `pgsql15,pgsql18,mysql84,mysql9` | 622 tests, 5759 assertions, 0 skipped; Pint, PHPStan level 9 and deptrac clean |
| Local replay of the CI push matrix: PHP 8.3 and 8.5 × Laravel 12 and 13 × `pgsql18`, `mysql84` | 8 of 8 pass, 330 tests each (on `pgsql18` the MySQL-only read-only test is skipped) |
| PHP 8.3, Laravel 12 and 13: Pint, PHPStan, deptrac | clean |

The first replay found one faulty test: it searched a whole stack trace for the secret, including the test's own arguments, and failed where PHP keeps arguments in traces. The library redacted correctly; the test was fixed.

## Acceptance criteria
| Criterion | Evidence |
|---|---|
| Deterministic planning | `DeliveryPlanTest`, `PlanningDeterminismTest` |
| Statement budget holds | `RecordQueryBudgetTest`: 3 statements with five destinations. **MySQL needs 4** for a new message with an idempotency key (I-28) |
| Cross-tenant planning is impossible | `CrossTenantPlanningTest` |
| Secrets at rest only as ciphertext | `SecretEncryptedAtRestTest` |

All tests named in phase-03 §11–13 exist.

## Deviations and decisions
consistency-review I-24…I-28; open-decisions OD-15 (decided by implementer: `EndpointManager` behaviour the docs leave open).

## Known issues and risks
- Nothing is sent yet. Deliveries stay `pending` until P4 and P5.
- **P5 must check for archived endpoints before sending.** An archive that commits between planning and the delivery insert leaves a `pending` delivery (I-27). `ArchiveDuringRecordingTest` pins this.
- Changing an endpoint locks its row, so it waits for open host transactions that have recorded a delivery for it, and recordings wait for the change. Long host transactions delay endpoint changes. Tested for archive only.
- Archiving cancels the whole backlog in one transaction and updates messages one at a time. Not tested with a large backlog.
- Messages completed by an archive raise no `MessageCompleted` event; that event is P6.
- Every `record()` reads the tenant's endpoints. Benchmark in P11.
- The URL check covers scheme and port only. Address checks (SSRF) are P7b, as is signing with both secrets during a rotation.
- Mutation testing was not run for this phase.

## Remaining work for later phases
Claiming, leases and Redis wake-up (P4), sending (P5).

## Ready for review: yes
