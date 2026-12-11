# P3: Delivery Planning and Persistence

## 1. Objective
Turn each recorded message into one delivery per subscribed endpoint, deterministically and inside the recording transaction. Provide tenant-scoped endpoint management with encrypted secrets and audit.

## 2. Scope
`EndpointManager` (create, update, enable, disable, archive, rotateSecret basic, find, list); `DbEndpointRepository`; `SecretCipher` (`LaravelSecretCipher`) + `SecretGenerator`; `SubscriptionMatcher`; `DbDeliveryPlanner` (replaces the P2 seam); `DeliveryRepository::insertPlanned`; creation of the breaker row with the endpoint (the breaker logic itself is P9); cancellation of pending deliveries on archive; the `messaging_audit_log` writer (`DbAuditLog`); the `EndpointChanged` event; save-time URL validation (steps 1–3 of SSRF and a resolution check through the P7a `UrlPolicy`/`IpRangePolicy` if available, otherwise a basic scheme and port check with a TODO linked to P7b).

## 3. Explicit non-scope
Claiming and sending (P4/P5); secret dual-signing (P7b); full SSRF at send time (P7b).

## 4. Prerequisites
P2.

## 5. Architectural decisions applied
ADR-006 (message versus delivery), ADR-007 (destination isolation), ADR-021 (deterministic planning), ADR-019.

## 6. Required components
EndpointManager, endpoint and delivery repositories, planner, matcher, cipher, audit log.

## 7. Required contracts
`DeliveryRepository` (insertPlanned, cancelPendingForEndpoint), `SecretCipher`, the internal `EndpointRepository`.

## 8. Database changes
None.

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `src/Domain/Delivery/{SubscriptionMatcher,DeliveryPlan,PlannedDelivery}.php` | Pure planning |
| `src/Application/Endpoints/EndpointManager.php` | Use cases plus audit |
| `src/Application/Recording/DbDeliveryPlanner.php` | Planning query plus plan |
| `src/Infrastructure/Security/LaravelSecretCipher.php`, `SecretGenerator.php` | Secrets |
| `src/Infrastructure/Database/Repositories/{DbEndpointRepository,DbDeliveryRepository,DbAuditLog}.php` | SQL |

## 10. Implementation tasks
1. `SubscriptionMatcher` and `DeliveryPlan` (sort by endpoint id; archived excluded; disabled included).
2. Endpoint validation: name, URL, `event_types` (1..100 patterns, each an exact type, `prefix.*` or `*`), timeouts against the lease constraint, and max attempts.
3. The EndpointManager methods, each in its own `TransactionRunner` transaction: write, audit row, `config_version` increment, breaker row on create, and the cancel-pending step on archive (followed by settle of the affected messages; the settle procedure comes from P4, so in P3 implement the settle SQL in `DbMessageRepository::settle` now, because archiving needs it).
4. The recorder integrates the planner: plan before the message INSERT, insert the message with the final status and count, then a multi-row INSERT of deliveries with `available_at = db_now()`, `max_attempts` = endpoint override or config, and `endpoint_config_version`.
5. One-time secret disclosure in `CreatedEndpoint` / `RotatedSecret`. `SigningSecret` redaction behaviors.

## 11. Unit tests
`SubscriptionMatcherTest`, `DeliveryPlanTest`, `EndpointDefinitionValidationTest`, `SecretGeneratorTest`, `SigningSecretRedactionTest`.

## 12. Integration tests
`CrossTenantPlanningTest`, `PlanningDeterminismTest`, `RecordQueryBudgetTest` (≤ 3 statements), `NoDestinationsTest`, `DisabledEndpointStillPlannedTest`, `ArchivedEndpointNotPlannedTest`, `EndpointCrudAuditTest`, `ArchiveCancelsPendingTest`, `SecretEncryptedAtRestTest`, `BreakerRowCreatedTest`, `EndpointNameUniquePerTenantTest`.

## 13. Failure tests
A host rollback removes the deliveries too. An archive racing a recording: whichever commits first wins. Prove that no delivery is left `pending` for an archived endpoint after both commit. If the recording commits after the archive, its planning SELECT excludes the archived endpoint. If before, the archive cancels it. With READ COMMITTED, the gap where planning read the endpoint before the archive committed but inserted the delivery after the archive's cancel ran is closed by the pipeline's send-time archived check (message-lifecycle §2). Write a test for that interleaving too.

## 14. Security considerations
Secrets are encrypted before any INSERT and never returned by find/list. The audit context never includes secrets. The URL is validated at save time (not the security control, see ssrf-protection).

## 15. Dependencies on other phases
P2. It blocks P4.

## 16. Deliverables
Planning and endpoint management with tests.

## 17. Acceptance criteria
Deterministic planning proven. The statement budget holds. Cross-tenant planning is impossible. Secrets are at rest only as ciphertext.

## 18. Definition of Done
Green matrix, docs untouched or updated through the consistency review, report, approval.

## 19. Known risks
The planning SELECT inside every host transaction adds latency proportional to the endpoint count. Benchmark in P11 (B1 with 10 and 50 endpoints).

## 20. AI-agent execution instructions
Planning must not query outside the tenant. Do not add caching of endpoints, because correctness comes before speed. Any cache would need an ADR. Use `TransactionRunner` for EndpointManager writes, never the host's transaction.
