# Architecture Overview: Authoritative Baseline

Status: **Authoritative**. When another document disagrees with this one, this document wins until a change request is accepted (see [open-decisions](open-decisions.md)).

## 1. What LRM is

Laravel Reliable Messaging (LRM) is a Composer package for Laravel 12 and 13 on PHP ≥ 8.3. It provides:

1. **Transactional Outbox**: a host application records an outbound message in the *same database transaction, on the same connection* as its business writes. LRM plans one **delivery** per subscribed webhook endpoint in that same transaction.
2. **Reliable HTTP delivery**: long-running LRM workers claim deliveries using database row locking and leases, send them over HTTPS with HMAC-SHA256 signatures, retry with exponential backoff and full jitter, protect endpoints with a per-endpoint circuit breaker, and dead-letter what cannot be delivered.
3. **Transactional Inbox**: LRM receives external webhooks, verifies them, durably stores them **before** acknowledging with HTTP 202, and processes them asynchronously. Processing is idempotent: the host's business writes and the inbox completion share one transaction.

LRM does not need Redis, Kafka, RabbitMQ or any cloud service. The database is the only authority.

## 2. Frozen decisions

These decisions are frozen. To change one you must file an Architecture Change Request (ACR) in [open-decisions](open-decisions.md) together with a new or superseding ADR.

| # | Decision | ADR |
|---|---|---|
| F1 | PHP ≥ 8.3; Laravel 12, 13 (11 dropped by ACR-001); strict types; PHPStan/Larastan level 9; Pint | [technology-decisions](technology-decisions.md) |
| F2 | PostgreSQL and MySQL, with database-specific adapters behind one behavioral contract | ADR-012 |
| F3 | Claiming with `FOR UPDATE SKIP LOCKED` on both engines. Startup **refuses** to run on any server that cannot provide it. No unsafe fallback | ADR-004 |
| F4 | Standalone package: service provider, facade, config, migrations, Artisan, events, DI, test utilities | ADR-013 |
| F5 | Outbound (Transactional Outbox) and inbound (Transactional Inbox) | ADR-001, ADR-011 |
| F6 | At-least-once delivery. Never exactly-once network delivery | ADR-002 |
| F7 | Unordered delivery. No global or per-aggregate ordering in v1.0 | ADR-014 |
| F8 | HTTP is the only transport in v1.0, behind a pluggable `TransportDriver` | ADR-013, ADR-020 |
| F9 | Multi-tenancy: shared database (`tenant_id`) **and** a separate database per tenant | ADR-019 |
| F10 | Redis is optional, used only for acceleration. It is never the authority for durability, ownership, scheduling, dead letters or idempotency | ADR-016 |
| F11 | Production-grade core first. No broker, no workflow engine, no dashboard | [scope-v1](../product/scope-v1.md) |

## 3. Non-negotiable mechanisms

- **Atomic recording.** The message row and its delivery rows are inserted on the host's connection inside the host's open transaction. `OutboxRecorder` **throws** `OutboxTransactionRequired` if that connection has no open transaction (`transactionLevel() === 0`). `afterCommit` callbacks only *wake* workers. They never write durable state.
- **Message ≠ delivery.** One `outbox_messages` row has 0..N `outbox_deliveries` rows, one per endpoint, unique on `(message_id, endpoint_id)`. Status, attempts, retry schedule, lease, failure and dead-letter state live on the delivery.
- **Short claim transactions.** A claim is one transaction. It selects eligible rows with `FOR UPDATE SKIP LOCKED`, marks them `in_flight` with a fresh `lease_token` and `lease_expires_at`, and commits **before** any network I/O.
- **Conditional writes.** Every state change made by a worker includes `WHERE id = ? AND lease_token = ? AND status = 'in_flight'`. If zero rows are affected, the worker no longer owns the row. It must discard its result and must not write.
- **Database time.** Every comparison of leases, availability and probe timing uses the database server clock (`now()` on PostgreSQL, `UTC_TIMESTAMP(6)` on MySQL). Worker clocks are never used for these comparisons.
- **Attempt accounting.** `attempt_count` is incremented by the *begin-attempt* conditional update, immediately before network I/O. Claiming does not increment it, and neither does a circuit-breaker deferral.
- **Append-only history.** LRM only ever `INSERT`s into `outbox_attempts`, `inbox_attempts` and `messaging_audit_log`. The only deletion is retention pruning.
- **Events after commit.** Laravel lifecycle events are dispatched only after the state-changing transaction commits. An exception in a listener never rolls back LRM state.

## 4. Glossary

| Term | Definition |
|---|---|
| **Message** | An immutable record of something that happened in the producer (`outbox_messages`). It is identified by a UUIDv7 `message_id`. |
| **Delivery** | The obligation to send one message to one endpoint (`outbox_deliveries`). It is the unit of claiming, retrying and dead-lettering. |
| **Attempt** | One execution of a delivery or inbox processing step, recorded append-only in `outbox_attempts` / `inbox_attempts`. |
| **Endpoint** | A tenant-owned HTTP destination with subscriptions and a signing secret (`webhook_endpoints`). |
| **Subscription** | An event-type pattern on an endpoint: an exact type (`order.placed`), a prefix wildcard (`order.*`) or everything (`*`). |
| **Planning** | Computing the deliveries for a message, deterministically, inside the recording transaction. See ADR-021. |
| **Claim** | The atomic transfer of eligible rows from `pending` to `in_flight` under a lease. |
| **Lease** | Time-bounded ownership: `lease_token` (UUID) plus `lease_expires_at` (database time) plus `leased_by` (worker id). |
| **Begin-attempt** | A conditional update that renews the lease, sets `attempt_started_at` and increments `attempt_count` right before network I/O or processing. |
| **Stale worker** | A worker whose lease token no longer matches the stored row. Its writes are rejected. |
| **Recovery** | Returning rows from `in_flight`/`processing` with an expired lease to an eligible or terminal state. |
| **Dead letter** | A delivery or inbox message in status `dead_lettered`. Nothing processes it automatically again. An operator can replay it. |
| **Replay** | An operator moving a dead letter back to `pending` with a new attempt budget. Its history is preserved. |
| **Deferral** | Rescheduling without consuming an attempt. Used when the circuit is open or the endpoint is disabled. |
| **Circuit** | The per-endpoint breaker state (`closed`, `open`, `half_open`). |
| **Probe** | The single attempt allowed while a circuit is `half_open`, guarded by `probe_token`. |
| **Inbox message** | A durably stored external webhook (`inbox_messages`). |
| **Source** | A named inbound sender definition: verification scheme, secrets, idempotency strategy and tenant resolution. |
| **Processor** | Host code (`InboxProcessor`) that applies an inbox message's business effects. |
| **Tenant context** | An explicit value object (`TenantContext`: tenant id plus connection name) passed to every repository call. |
| **Producer** | The logical name of the recording application (`config('reliable-messaging.producer')`). It scopes outbox idempotency keys. |
| **Worker** | A long-running Artisan process (`outbox:work`, `inbox:work`), identified by `worker_id` = `{hostname}:{pid}:{8 random hex}`. |

## 5. Canonical status vocabularies

These exact lowercase strings are stored in the database and appear in events and metrics. No other spelling is allowed.

| Entity | Statuses | Terminal statuses |
|---|---|---|
| `outbox_messages.status` | `pending`, `completed`, `dead_lettered`, `no_destinations` | `completed`, `no_destinations` (`dead_lettered` can return to `pending` through replay) |
| `outbox_deliveries.status` | `pending`, `in_flight`, `delivered`, `dead_lettered`, `cancelled` | `delivered`, `cancelled` (`dead_lettered` can be replayed) |
| `inbox_messages.status` | `pending`, `processing`, `processed`, `dead_lettered`, `skipped` | `processed`, `skipped` (`dead_lettered` can be replayed) |
| `outbox_circuit_breakers.state` | `closed`, `open`, `half_open` | none |
| Failure class | `transient`, `permanent`, `security`, `configuration` | n/a |
| `outbox_attempts.outcome` | `delivered`, `transient_failure`, `permanent_failure`, `security_failure`, `configuration_failure`, `abandoned` | n/a |
| `inbox_attempts.outcome` | `processed`, `skipped`, `transient_failure`, `permanent_failure`, `abandoned` | n/a |

The state machines are defined in [message-lifecycle](message-lifecycle.md).

## 6. Naming conventions

- **Package name:** Laravel Reliable Messaging (LRM). Composer name: `gajendrarahul/laravel-reliable-messaging`. Root PHP namespace: `Gajendrarahul\ReliableMessaging\` (OD-01, decided 2026-12-11).
- **Config file:** `config/reliable-messaging.php`, with keys accessed as `reliable-messaging.*`.
- **Facade:** `Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging`.
- **Tables:** `outbox_messages`, `webhook_endpoints`, `outbox_deliveries`, `outbox_attempts`, `inbox_messages`, `inbox_attempts`, `outbox_circuit_breakers`, plus the supplementary `messaging_audit_log`. A table prefix is configurable (`reliable-messaging.database.table_prefix`, default empty).
- **Identifiers:** UUIDv7 for every primary key that LRM generates, created in the application. `lease_token` and `probe_token` are random UUIDv4 (time ordering is irrelevant there, and unpredictability is desirable).
- **Timestamps:** UTC, microsecond precision, with the `_at` suffix.
- **Commands:** `outbox:*`, `inbox:*`, `messaging:*`.
- **Events:** `Gajendrarahul\ReliableMessaging\Events\{Outbox|Inbox|Circuit|Endpoint|Worker}\<PastTenseVerb>`, for example `Outbox\DeliverySucceeded`.
- **Metrics:** `messaging_<area>_<name>_<unit>` in Prometheus style, for example `messaging_delivery_attempts_total`.
- **Event types (producer domain):** lowercase dot-separated, matching `^[a-z0-9]+(?:[._-][a-z0-9]+)*$`, at most 150 characters (for example `order.placed`).
- **Mermaid participants:** `HostApp`, `OutboxRecorder`, `DeliveryPlanner`, `DB`, `Worker`, `ClaimStrategy`, `DeliveryPipeline`, `CircuitBreaker`, `SsrfGuard`, `HttpTransport`, `Endpoint`, `Sender`, `InboxController`, `InboxWorker`, `InboxProcessor`. All diagrams use these names.

## 7. Default configuration values

Every document must use these defaults. They live in `config/reliable-messaging.php`.

| Key | Default | Source |
|---|---|---|
| `retry.initial_delay_seconds` | 5 | Brief §4.6 |
| `retry.multiplier` | 2 | Brief §4.6 |
| `retry.max_delay_seconds` | 3600 | Brief §4.6 |
| `retry.max_attempts` | 12 | Brief §4.6 |
| `retry.retry_after_max_seconds` | 3600 | Proposed |
| `http.timeout_seconds` | 15 | Brief §4.6 |
| `http.connect_timeout_seconds` | 5 | Brief §4.6 |
| `delivery.lease_seconds` | 60 | Proposed (≥ connect + timeout + 30-second margin, validated at boot) |
| `delivery.lease_safety_margin` | 30 | Proposed |
| `delivery.batch_size` | 10 | Proposed |
| `delivery.poll_min_sleep_ms` / `poll_max_sleep_ms` | 250 / 5000 | Proposed |
| `delivery.recovery_interval_seconds` | 30 | Proposed |
| `delivery.endpoint_disabled_defer_seconds` | 300 | Proposed |
| `delivery.max_deferral_seconds` | 604800 (7 days) | OD-04 |
| `outbox.max_payload_bytes` | 262144 (256 KiB) | Proposed |
| `http.max_response_bytes` | 65536 | Proposed |
| `http.response_excerpt_bytes` | 2048 | Proposed |
| `circuit_breaker.failure_threshold` | 5 consecutive transient failures | Proposed |
| `circuit_breaker.open_seconds` | 60 | Proposed |
| `circuit_breaker.max_open_seconds` | 900 | Proposed |
| `circuit_breaker.probe_lease_seconds` | = `delivery.lease_seconds` | Proposed |
| `security.signature_tolerance_seconds` | 300 | Proposed |
| `security.secret_rotation_overlap_seconds` | 86400 | Proposed |
| `security.allowed_ports` | `[443]` | Proposed |
| `inbox.max_body_bytes` | 1048576 (1 MiB) | Proposed |
| `inbox.lease_seconds` | 300 | Proposed |
| `retention.delivered_days` | 7 | Proposed |
| `retention.inbox_processed_days` | 30 | Proposed (must be at least the sender's retry horizon) |
| Retention of dead letters (no configuration key) | never pruned automatically | Proposed |

## 8. Supported infrastructure (summary)

| Component | Certified | Refused at startup |
|---|---|---|
| PostgreSQL | 15, 16, 17, 18 | < 9.5 (no SKIP LOCKED). 9.5–14 are not certified: they run with a startup warning, and 14 reached end of life in November 2026 |
| MySQL | 8.4 LTS and the current 9.x Innovation release | < 8.0.1 (no SKIP LOCKED); MariaDB (OD-03); `binlog_format` ≠ `ROW` |

The full matrix and the verified sources are in [compatibility-matrix](../release/compatibility-matrix.md) and [technology-decisions](technology-decisions.md).
