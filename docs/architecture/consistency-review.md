# Architecture Consistency Review

Review date: 2026-12-11. Scope: every document under `docs/` (104 Markdown files, listed below). Method: (1) a mechanical check that every required file exists and is non-empty, every phase has its 20 sections, every ADR has all of its sections, and all 17 mandatory diagrams are present; (2) an automated check of every relative link and anchor; (3) a manual cross-reading of the 14 topics required by brief §17, comparing each fact with the authoritative documents (overview, schema spec, lifecycle).

## Reviewed documents

All files in `product/` (5), `architecture/` (13 including this file), `database/` (8), `tenancy/` (6), `api/` (7), `reliability/` (6), `security/` (7), `observability/` (4), `testing/` (7), `implementation/` (15), `adr/` (22), `release/` (4), plus `docs/README.md`.

## Topic-by-topic results

| Topic | Authoritative source | Result |
|---|---|---|
| Transaction boundaries | database-overview (T1–T12) | Consistent after fixes C-01 and C-02 |
| Database connections | connection-management | Consistent after fix C-07 |
| PostgreSQL and MySQL locking | postgresql-strategy, mysql-strategy, concurrency-model | Consistent. The global lock order was extended in fix C-03. |
| Message and delivery status | architecture-overview §5, message-lifecycle | Consistent. A grep found no non-canonical status strings (`retry_scheduled`, `failed`, `in-flight`). |
| Retry counting | retry-policy, data-dictionary, message-lifecycle | Consistent after fix C-05 (internal errors) |
| Lease ownership | lease-management, concurrency-model | Consistent after fix C-04 (endpoint timeouts) |
| Circuit breaker behavior | circuit-breaker | Consistent. Deferral never consumes attempts (stated in 5 documents, no contradiction). Counting rules match failure-handling. |
| Inbox acknowledgement | inbox-api, idempotency, ADR-011 | Consistent. 202 only after commit, and duplicates get 202. Verification order resolved as ACR-002. |
| Idempotency | idempotency, schema spec | Consistent. Every unique key appears identically in schema-specification, indexes-and-constraints and idempotency. |
| Tenant isolation | tenancy/*, schema spec | Consistent after fix C-06 (contract layering) |
| HTTP security | security/*, transport-contracts | Consistent. Redirects, TLS, ports and pinning are described identically. |
| Redis dependency | ADR-016 | Consistent. Every mention is optional or non-authoritative. Health treats Redis as WARNING only. |
| Version 1.0 scope | scope-v1, feature-matrix, goals | Consistent. The additional commands are justified in scope-v1. No Kafka, AWS, RabbitMQ or dashboard work in any phase. |
| Phase dependencies | master-roadmap vs each phase §4/§15 | Consistent. P7 split into P7a/P7b is reflected in P5, P7 and P8. |

## Identified contradictions and resolutions

| ID | Contradiction | Resolution |
|---|---|---|
| C-01 | The first draft of the recording sequence diagram inserted the message and then UPDATEd `delivery_count`/`status`. The phase spec required one INSERT. | Diagram redrawn: plan first (SELECT endpoints), then a single message INSERT with the final status, then a multi-row deliveries INSERT. Statement budget ≤ 3 stated in sequence-diagrams, P3 and integration-testing. |
| C-02 | postgresql-strategy applied `statement_timeout = 30s` to all of T2–T12. T8 contains host processor statements, which can legitimately run longer. | T8 sets only `lock_timeout`. Statement timeouts apply to T2–T7 and T9–T12. |
| C-03 | The global lock order omitted `webhook_endpoints`, although archive transactions lock an endpoint and then cancel its deliveries and settle messages. | Order is now `webhook_endpoints → outbox_deliveries → outbox_attempts → outbox_circuit_breakers → outbox_messages`, with a written argument for why T1's insert order is safe. |
| C-04 | concurrency-model said boot validation used the *maximum* endpoint timeout override (60 + 30 s), which the default lease of 60 s could never satisfy. | Boot validation checks the global defaults. Endpoint overrides are validated at save time against the lease. A runtime clamp guards against configuration drift (lease-management). |
| C-05 | failure-handling rule 5 said internal pipeline errors leave the item `in_flight` for recovery. For errors **before** begin-attempt, recovery releases without consuming an attempt, which would loop a poison item forever. | Internal errors now run begin-attempt if needed and record `internal_error` (transient, counted). Poison items are bounded by `max_attempts`. The breaker ignores `internal_error`. |
| C-06 | The `TenantContextResolver` contract referenced `Illuminate\Http\Request`, which violates dependency-rules (Contracts may depend only on Domain). | Replaced with the Domain value object `InboundRequest`. |
| C-07 | The MySQL worker session `innodb_lock_wait_timeout = 5` also applied to host processors in inbox workers, which was not documented. | Documented, with `inbox.mysql_lock_wait_timeout` added. |
| C-08 | metrics.md left the backlog-gauge collection strategy ambiguous (workers versus commands). | Decided: workers never collect. `outbox:status --metrics` or `messaging:health` push the gauges. The option was added to artisan-commands. |
| C-09 | public-api listed `outbox.require_transaction`, implying a config toggle for a non-negotiable mechanism. | Key removed. The table states the requirement is not configurable. |
| C-10 | Options referenced elsewhere were missing from artisan-commands (`--profile`, `--tenant-timeout`, `--exact`, `--metrics`) and from the public-api config table (`max_consecutive_internal_errors`, `ca_bundle`, `status_overrides`, `tenancy.resolvers`, `inbox.route.tenant_parameter`, observability toggles). | All added. |
| C-11 | event-contracts assigned `DeliveryCancelled` to P6, but archive cancellation is built in P3. | Marked P3/P6. |
| C-12 | indexes-and-constraints originally defined the planning index as `(tenant_id, enabled, archived_at)`, while planning deliberately includes disabled endpoints. | Index changed to `(tenant_id, archived_at)` in both schema-specification and indexes-and-constraints. |
| C-13 | inbox-api's replay-window note used database time, while replay-protection specifies the application clock with NTP. | Aligned to the application clock, and health checks the PHP-to-database clock skew. |
| C-14 | Brief §4.2 order (verify signature, then resolve tenant) cannot work with per-tenant secrets. | ACR-002: resolve the tenant from routing data only, then verify. The intent (nothing unverified is trusted or stored) is preserved. |

## Brief conformance notes

- **Brief §4.1** "persist message, then planned deliveries": implemented in that order within one transaction. Planning is computed (read-only) before the message INSERT. This order matters only for the statement budget, not for semantics.
- **Brief §5** "seven core tables": all seven are specified. An eighth supplementary table, `messaging_audit_log`, satisfies §4.7 "operator audit information". No core table was renamed.
- **Brief §9 commands**: all eight are specified. The three additional commands (`inbox:prune`, `outbox:discard-dead-letters`, `inbox:discard-dead-letters`) are justified in scope-v1.
- **Brief §3.2** "MySQL must use an explicitly tested compatible claiming strategy": SKIP LOCKED on ≥ 8.0.1 with ROW binlog, READ COMMITTED, and EXPLAIN-verified index use. No fallback.

## Unresolved questions (require the user)

| Item | Needed by | Recommendation |
|---|---|---|
| OD-02 license | P12 | MIT |
| OD-04 maximum deferral age | P9 | Accept `max_deferral_seconds` = 7 days, which dead-letters with `deferral_expired` |
| ACR-001 Laravel 11 (security EOL 2026-03-12) | P0 matrix | **Closed 2026-12-11:** dropped |

## Items to verify during implementation (not contradictions)

- Exact Composer constraints for Testbench, Larastan, deptrac and PHPUnit on each Laravel and PHP combination (P0, technology facts V6, V7, V12).
- Standard Webhooks test vectors versus hmac-signatures (P7, technology decision D9).
- PostgreSQL `xmax = 0` insert detection on all certified versions, with the id-comparison fallback (P8).
- `dns_get_record` AAAA behavior in container images (P7).
- Laravel `afterCommit` semantics with nested transactions on 12 and 13 (P2).
- The capability check's schema-version detection mentioned in versioning-policy is first needed in 1.1. P1 implements table and index presence only.

## Architectural risks

| Risk | Impact | Mitigation | Owner phase |
|---|---|---|---|
| Message-row contention in the settle step for very large fan-outs (more than 100 endpoints) | Serialized completions per message | Measure in B2. A possible future optimization is a counter-based settle (an ADR is needed). | P11 |
| Shared-database tenant fairness (OD-08) | A noisy tenant delays others | `--tenant` / `--exclude-tenant` pools | P4 docs, P11 measurement |
| Sequential per-worker HTTP (OD-09) | Workers are needed in proportion to endpoint latency | Horizontal scaling. Concurrent sending is a v1.x candidate. | P11 |
| Unbounded deferral (OD-04) | Invisible stuck deliveries | Health and status deferred-age reporting until the decision | P9 |
| Update-heavy hot tables | Bloat and vacuum pressure | Partial indexes, fillfactor guidance, pruning | P11 |
| Separate mode with thousands of tenants | Cycle time and connection churn | Sharding, a purge policy, benchmark B8 | P11 |
| Platform-dependent DNS resolution | SSRF false negatives or positives | The `DnsResolver` seam, documented requirements, tests | P7 |

## Final consistency status

**PASS, with 3 open user decisions.** OD-01 was closed on 2026-12-11. No known contradiction remains between documents. All 14 issues found (C-01 to C-14) are resolved in the documents. The open items above are explicit decisions or verifications assigned to phases, not inconsistencies. OD-01 is answered, so P0 can start once the user approves it.

## Implementation-time findings

Implementing agents append findings here: date, phase, the documents involved, the contradiction, and the proposed resolution.

| ID | Date / phase | Documents | Finding | Resolution |
|---|---|---|---|---|
| I-01 | 2026-12-11 / P0 | technology-decisions V3, compatibility-matrix, ACR-001 | **Laravel 11 cannot be installed with Composer's default policy.** All 35 open `laravel/framework` advisories that affect 11.57.2 (the last 11.x release) have no 11.x fix, among them CVE-2026-142610 (high, fixed only in 12.74.0 and 13.44.1). Composer (verified with 2.10.2) blocks such versions by default, so `illuminate/*: ^11.0` does not resolve. With blocking disabled (`COMPOSER_NO_BLOCKING=1`, diagnostic only) Laravel 11 passes the full P0 suite. | **Stopped and escalated** as new evidence on ACR-001. The CI Laravel 11 cells fail until the user decides. The P0 rule "do not drop a Laravel version on your own" applies. **Closed 2026-12-11:** the user decided to drop Laravel 11. |
| I-02 | 2026-12-11 / P0 | technology-decisions V12, contracts (`IdGenerator`), phase-01 | V12 is wrong for LRM's declared dependencies: none of the `illuminate/*` components requires `ramsey/uuid` (`illuminate/support` only suggests it). Only `laravel/framework` requires it. | OD-11. **Closed 2026-12-11:** dependency approved (ADR-022). |
| I-03 | 2026-12-11 / P0 | compatibility-matrix ("Composer constraints") | The placeholder dev constraints did not match what resolves: `deptrac/deptrac` is 4.x (not ^3.0), `infection/infection` ^0.35 (not ^0.29), `laravel/pint` ^1.24. `phpstan/phpdoc-parser: ^2.1` is needed as a dev floor, because under `--prefer-lowest` deptrac otherwise pulls `phpdocumentor/type-resolver` 1.9, which crashes against the phpdoc-parser 2.x bundled in PHPStan. PHPUnit 13 needs PHP ≥ 8.4.1, so `^11.5 \|\| ^12.0` stays correct for the 8.3 floor. | compatibility-matrix updated with the verified constraints. |
| I-04 | 2026-12-11 / P0 | compatibility-matrix, versioning-policy | Composer security blocking also raises the effective floor of `--prefer-lowest`: the lowest installable Laravel 12 and 13 releases are the newest ones without advisories (12.77.0, 13.46.0 on this date), not 12.0 / 13.0. The `^12.0` / `^13.0` lower bounds stay nominal, so hosts are not forced to upgrade by LRM itself. | Recorded. No constraint change. |
| I-05 | 2026-12-11 / P0 | phase-00 §10 step 5 | The spec places `DatabaseAvailabilityTest` in `tests/Support/`. It is in `tests/Integration/`, so that it belongs to the Integration suite. It reads `LRM_TEST_DATABASES` (CI always sets it), fails on an unreachable listed server, and skips only when the variable is unset. | Implementer decision. |
| I-06 | 2026-12-11 / P0 | phase-00 §2, threat-model T20 | The spec says "no `==` on signature variables". The rule also flags `!=`, `===` and `!==`, because strict comparison leaks timing too. Comparisons with `null`, `true` or `false` are allowed. | Implementer decision (stricter, same intent). |
| I-07 | 2026-12-11 / P0 | testing-strategy (CI matrix), phase-00 §2 | testing-strategy lists PostgreSQL 15–18 nightly; the P0 compose file has 15 and 18 only (as P0 specifies). The nightly matrix runs 15 and 18. | PostgreSQL 16 and 17 services to be added by P11 (certification). |
| I-08 | 2026-12-11 / P0 | public-api, facade-design | Laravel's `mergeConfigFrom` merges only the top level. A host that publishes the config and deletes a nested key loses that default. | P1 `ConfigValidator` must report every missing nested key by name, rather than assume a default. |
| I-09 | 2026-12-11 / P0 | phase-00 §9 | The PHPStan rule fixtures cannot use the real package class names (PHPStan's test harness locates classes only through the Composer autoloader, and autoloading fake `Contracts\TenantAwareRepository` would collide with the real one in P1). The rules take their namespaces as constructor arguments, defaulting to the real names; the fixtures live under `Tests\Unit\PHPStan\Fixture`. | Implementer decision. |
| I-10 | 2026-12-11 / P1 | schema-specification (shared conventions), idempotency | The spec gives MySQL `utf8mb4` but no collation. The server default (`utf8mb4_0900_ai_ci`) ignores case and accents, so idempotency keys `abc` and `ABC` would collide on MySQL but not on PostgreSQL, and the inbox would drop a real message as a duplicate. | Tables use `utf8mb4_0900_bin`. See OD-12. Tested by `CheckConstraintTest::test_idempotency_keys_are_compared_exactly`. |
| I-11 | 2026-12-11 / P1 | schema-specification (`code` type) | MySQL code columns are `CHARACTER SET ascii` with its case-insensitive default collation, so a CHECK accepts `PENDING` for `pending`. PostgreSQL rejects it. | **Closed 2026-12-11:** the user approved `ascii_bin` (OD-13). Spec and migrations updated. |
| I-12 | 2026-12-11 / P1 | phase-01 §10 step 4 | `SELECT @@transaction_isolation` shows the session value, not the level set for one transaction, so it cannot prove READ COMMITTED. | The test observes behaviour instead (a row committed by another connection becomes visible mid-transaction). |
| I-13 | 2026-12-11 / P1 | phase-01 §9, P0 PHPStan rule | The rule expected `Contracts\TenantAwareRepository`; phase-01 places tenancy contracts in `Contracts\Tenancy\`. | Followed phase-01 and updated the rule's default. |
| I-14 | 2026-12-11 / P1 | contracts (`TenantContextResolver`), phase-08 | The P1 contract signature needs `InboundRequest` and `SourceDefinition`, which belong to the inbox (P8). | Both added to `Domain\Inbox`. `SourceDefinition` has only `name`; P8 extends it. |
| I-15 | 2026-12-11 / P1 | phase-01 §2 (`lockTimeoutStatements`), connection-management | MySQL has only session-level lock timeouts, which must not leak into host connections. | `MySqlDialect::lockTimeoutStatements()` returns nothing. P4 sets the session value on worker connections. |
| I-16 | 2026-12-11 / P1 | schema-specification (per-table constraint lists) | The shared conventions give every `code` column a CHECK, but the per-table lists omit the failure-class columns. | CHECKs added to all four failure-class columns. |
| I-17 | 2026-12-11 / P1 | lifecycle-events rule 3 | `LaravelEventPublisher` isolates failures per event, not per listener: a throwing listener stops later listeners of that event. | P10 (final `EventPublisher`) must wrap each listener. |
| I-18 | 2026-12-11 / P1 | mysql-strategy (capability detection step 4) | Whether `MYSQL_ATTR_FOUND_ROWS` is set is not recorded. The strategy shows LRM's conditional updates work either way. | Not implemented. The `updated_at` invariant it relies on is enforced by `ConditionalUpdateRuleTest`. |
| I-19 | 2026-12-11 / P2 | contracts (`MessageSerializer`, exception hierarchy) | The serializer contract lists `decodeInbound()`, which belongs to the inbox, and says encoding failures throw `InvalidPayload`, an `InboxException`. `OutboxRecorder` documents `InvalidOutboxableEvent` for invalid values. | P2 omits `decodeInbound()` (added with the inbox). Encoding failures throw `InvalidOutboxableEvent` naming `payload` or `metadata`. |
| I-20 | 2026-12-11 / P2 | phase-02 §10 task 3 and §17, sequence-diagrams | The budget "1 INSERT, plus 1 SELECT on a duplicate" cannot hold on MySQL: the affected-row count of `ON DUPLICATE KEY UPDATE` depends on the host's `CLIENT_FOUND_ROWS` flag. Also, under REPEATABLE READ a plain SELECT cannot see a key committed after the host transaction's first read. | On MySQL every message **with** an idempotency key costs INSERT + SELECT, as task 3 describes, and the SELECT is a locking read (`FOR SHARE`). PostgreSQL meets the budget as written. Tested by `MessageRepositoryTest` and `IdempotentRecordingTest`. |
| I-21 | 2026-12-11 / P2 | phase-02 §10 task 5, sequence-diagrams | `DB::connection($c)->afterCommit()` attaches the callback to the newest open transaction on **any** connection. With a second connection's transaction open, `MessageRecorded` could fire before the message commits, or after it rolled back. | `DbHostTransaction` attaches the callback to the transaction record of the recording connection. Tested by `NestedTransactionAfterCommitTest`. |
| I-22 | 2026-12-11 / P2 | event-contracts, sequence-diagrams §1 | `MessageRecorded` has a `duplicate` field, but the sequence diagram registers the after-commit callback only for new messages. | The event is published for both, with the flag set. The wake-up is sent only for new messages. |
| I-23 | 2026-12-11 / P2 | contracts, facade-design, dependency-rules, public-api | (a) The Application layer needs to see the host's transaction, and no contract covers it. (b) `OutboxRecorder` is listed as a singleton but depends on request-scoped tenancy services. (c) `Support\RecordsAsOutboxEvent` is in no layer. (d) `RecordOptions::onConnection()` is written as static but sits in a list of chainable options. | (a) Internal contract `HostTransaction`. (b) `OutboxRecorder` and `MessagingManager` are scoped bindings. (c) `Support` belongs to the Contracts layer. (d) Instance methods: `(new RecordOptions)->onConnection('x')`. |
| I-24 | 2026-12-11 / P3 | public-api (Manage endpoints), facade-design | The example calls `create()` without `actor`, which facade-design requires. | Example fixed. `PublicApiExampleTest` now runs it. |
| I-25 | 2026-12-11 / P3 | contracts (`DeliveryRepository`), phase-03 §10 task 3 | `cancelPendingForEndpoint()` returns `int`, but archiving has to settle the affected messages and raise `DeliveryCancelled` for each delivery, which needs their ids. | Returns `list<CancelledDelivery>`. Contract doc updated. |
| I-26 | 2026-12-11 / P3 | contracts, phase-03 §7 | `EndpointRepository` is named but not defined, and nothing covers writing the audit log or generating secrets from the Application layer. | Internal contracts `EndpointRepository`, `AuditLog` and `SecretGenerator`, listed in the contracts doc. |
| I-27 | 2026-12-11 / P3 | phase-03 §13, message-lifecycle §2 | §13 asks to prove that no delivery stays `pending` for an archived endpoint, and also describes an ordering where one does until the send-time check, which is built in P5. A MySQL host transaction under REPEATABLE READ can likewise plan from a snapshot taken before the archive committed. | No extra locking in `record()`. `ArchiveDuringRecordingTest` proves the lock-ordered case and pins the gap. **P5 must cancel deliveries of archived endpoints before sending** and update that test. |
| I-28 | 2026-12-11 / P3 | phase-03 §12 (`RecordQueryBudgetTest`, ≤ 3 statements) | MySQL needs a fourth statement for a new message with an idempotency key and at least one destination, for the reason in I-20. | Budget is 3, and 4 in that MySQL case. Tested by `RecordQueryBudgetTest`. |
| I-29 | 2026-12-11 / P4 | contracts (`MessageClaimStrategy`), dependency-rules | `supports(DatabaseCapabilities)` cannot be declared in `Contracts`, because `DatabaseCapabilities` is in Infrastructure. The Application layer also needs a way to get the right strategy. | `supports()` is on the abstract `SkipLockedClaimStrategy`. New internal contract `ClaimStrategyFactory`. |
| I-30 | 2026-12-11 / P4 | contracts (`lockExpired`, `findUnsettled`), artisan-commands | `outbox:recover-expired --tenant` must limit recovery in shared mode, but neither method takes a tenant filter. The settle sweep crosses tenants, so a list of message ids is not enough. | Both take a tenant filter. `findUnsettled()` returns tenant and message pairs. |
| I-31 | 2026-12-11 / P4 | component-design, dependency-rules | `RetryPolicy` implementations cannot be in `Domain\Retry`: the domain may not depend on `Contracts`. | They are in `Application\Retry`. `BoundedRetryPolicy` wraps any host policy to enforce the contract's dead-letter rule. |
| I-32 | 2026-12-11 / P4 | contracts, phase-04 §7, separate-database | The worker needs things no contract covers: writing attempts, preparing and reconnecting its database session, activating a tenant, cancelling a leased delivery, and waiting for a wake-up. `TenantIterator` was in Infrastructure, which the Application layer cannot use. | Internal contracts `AttemptRepository`, `WorkerDatabase` and `Tenancy\TenantActivation`; `DeliveryRepository::cancelLeased()`; `WakeupNotifier::wait()`; `DeferReason::TenantUnavailable`. `TenantIterator` moved to `Application\Dispatch`. |
| I-33 | 2026-12-11 / P4 | transport-contracts, phase-04 §3 | P4 needs a transport contract, but the pinned address, size limits, signature headers and failure classification belong to P5. | `TransportRequest` carries URL, headers, body and timeouts only. Until P5 every non-2xx result is transient, with code `http_<status>` or the result kind, and no response excerpt is stored. |
| I-34 | 2026-12-11 / P4 | I-27, phase-05 | The check that cancels a delivery for an archived endpoint was assigned to P5, but it belongs in P4's `EndpointGate` stage. | **Closes I-27.** Built in P4; `ArchiveDuringRecordingTest` updated. `DeliveryCancelled` gained `workerId`. |
| I-35 | 2026-12-11 / P4 | event-contracts (common fields) | "`tenantId`: always present" cannot hold for `WorkerStarted` and `WorkerStopping`: a worker serves many tenants. | Those two events have no `tenantId`. Event doc updated. |
| I-36 | 2026-12-11 / P4 | postgresql-strategy, phase-04 §12 | Seeding 1,000,000 delivered rows takes about 3 minutes per engine, too slow for every push. | `ClaimExplainTest` seeds 20,000 by default; `LRM_EXPLAIN_ROWS` overrides it. Run once at 1,000,000 on PostgreSQL 18 and MySQL 8.4: passed. |
| I-37 | 2026-12-11 / P4 | I-15, connection-management | The MySQL lock wait timeout has to be set per session. | `DbWorkerDatabase` sets it once on each new connection a worker or recovery command opens. **Closes I-15.** |
| I-38 | 2026-12-11 / P4 | failure-injection, dependency-rules | `Failpoint::hit()` calls in `src/` would make production code depend on `Testing\`. | Not added. P4's crash tests kill the process from a fake transport or a decorated repository, and drop the connection from a query listener. |
| I-39 | 2026-12-11 / P4 | recovery-architecture (settle sweep) | "On very large tables it runs only every 10th recovery cycle" gives no size that counts as very large. | Not implemented: the sweep runs every cycle, limited to 100 rows older than 5 minutes. Revisit with P11 benchmarks. |
| I-40 | 2026-12-11 / P4 | phase-04 §9 (`BLPOP` timeout = current sleep) | `BLPOP` counts whole seconds on older clients, and a timeout of 0 blocks for ever. | Waits under 1 s just sleep; longer ones block for the whole seconds. An idle worker therefore starts listening after about 750 ms with the default sleep range. |
| I-41 | 2026-12-11 / P4 | logging (standard context keys, message catalog) | P4 log lines do not yet carry `messaging.direction`, `correlation_id` or `event_type`, and recovery logs no per-item DEBUG line. Four messages the worker needs were not in the catalog. | Messages added to the catalog. The standard context keys are left to P10. |
| I-42 | 2026-12-11 / P5 | phase-05 §9, dependency-rules | The classifier and the `Retry-After` parser are listed under `Infrastructure\Http`, but the `Classify` stage is in Application, which may not depend on Infrastructure. | Both are pure and live in `Domain\Transport`. |
| I-43 | 2026-12-11 / P5 | transport-contracts (Guzzle constraints) | `stream: true` makes Guzzle use PHP's stream handler, which ignores curl options. DNS pinning would silently not apply. | The driver always uses the curl handler and caps the body with a sink. Doc updated. |
| I-44 | 2026-12-11 / P5 | transport-contracts (`TransportResult`), failure-handling | The result kinds are too coarse for the failure catalog (connect timeout or request timeout, failed handshake or bad certificate), and the catalog has no row for a reply that is not HTTP or for a status above 599. | `TransportResult` gained `failureCode`. A broken reply is `connection_reset`; a status above 599 is `http_5xx_other`. Doc updated. |
| I-45 | 2026-12-11 / P5 | contracts, phase-05 §7, phase-07 | No contract covers the destination check that `ResolveDestination` calls, or reading an endpoint's encrypted secret. The guard also needs the DNS resolvers that are listed under P7b. | Internal contract `DestinationGuard`; `EndpointRepository::signingSecret()`; `SystemDnsResolver` and `StaticDnsResolver` built in P5. |
| I-46 | 2026-12-11 / P5 | phase-05 §2 (interim guard) | `filter_var`'s private and reserved flags let multicast, NAT64 and `fec0::/10` addresses through. | The interim guard also blocks those, IPv4-mapped and 6to4 addresses, and refuses hosts that curl reads as an IP address (`2130706433`, `127.1`). |
| I-47 | 2026-12-11 / P5 | phase-05 §2, ssrf-protection | The interim guard's scope leaves `security.allowed_cidrs` and `security.extra_blocked_cidrs` unapplied. A range an operator adds is not blocked. | Left to P7b. Noted in ssrf-protection and the changelog. |
| I-48 | 2026-12-11 / P5 | dependency-rules (Composer) | The transport uses `guzzlehttp/psr7` and the PSR-7 interfaces directly. Both are installed with Guzzle but are not listed in `composer.json`. | Not listed, because a new production dependency needs an ADR. deptrac allows them in Infrastructure through a `PsrHttp` layer. For the maintainer to confirm. |
| I-49 | 2026-12-11 / P5 | logging (message catalog) | A host name that does not exist should be pointed out to the operator, but no message covers it. | `messaging.endpoint.host_not_found` added. |
