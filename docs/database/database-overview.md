# Database Overview

The database is LRM's **only durable authority**. It decides message durability, delivery ownership (leases), retry scheduling (`available_at`), dead letters and idempotency. Redis is never consulted for any of these (ADR-003, ADR-016).

## Tables

| Table | Owner of | Written by | Growth |
|---|---|---|---|
| `outbox_messages` | Event facts | `OutboxRecorder` (host transaction), the settle step | 1 row per recorded event |
| `webhook_endpoints` | Destinations, subscriptions, secrets | `EndpointManager` | Small (tens to hundreds per tenant) |
| `outbox_deliveries` | Delivery state, leases, retry schedule | Planner (insert), workers, recovery, replay | messages × subscribed endpoints |
| `outbox_attempts` | Outbound attempt history | Workers, recovery | deliveries × attempts |
| `inbox_messages` | Inbound facts and processing state | Inbox controller, inbox workers | 1 row per unique inbound webhook |
| `inbox_attempts` | Inbound processing history | Inbox workers, recovery | messages × attempts |
| `outbox_circuit_breakers` | Breaker state | Workers (completion transaction) | 1 row per endpoint |
| `messaging_audit_log` | Operator actions | Commands, managers | Low volume |

## Physical placement

- **Single tenant / shared database:** all tables live on the connection named in `reliable-messaging.database.connection` (default: the application's default connection), and **that must be the same connection the host uses for its business writes**.
- **Separate database per tenant:** all eight tables live **in every tenant database** and are created by tenant migrations. No LRM table exists in the central database. That would break atomicity (ADR-019).

## Transaction catalog

Every transaction LRM performs is listed here. Isolation is the engine default on PostgreSQL (`READ COMMITTED`) and is set explicitly to `READ COMMITTED` on MySQL for every transaction LRM owns (technology decision D7).

| # | Transaction | Owner | Statements | Locks held | Maximum duration |
|---|---|---|---|---|---|
| T1 | Record | Host | SELECT endpoints; INSERT message (idempotent); INSERT deliveries | Insert locks; a row lock on an existing message when an idempotency key collides | The host's transaction |
| T2 | Claim | Worker | SELECT … FOR UPDATE SKIP LOCKED LIMIT n; UPDATE → in_flight | The claimed rows | Milliseconds. No I/O |
| T3 | Begin-attempt | Worker | Single conditional UPDATE (autocommit) | One row | One statement |
| T4 | Complete | Worker | Conditional UPDATE delivery; INSERT attempt; UPDATE breaker (if needed); SELECT message FOR UPDATE + settle | delivery → breaker → message | Milliseconds |
| T5 | Release / defer | Worker | Conditional UPDATE → pending (no attempt consumed) | One row | One statement |
| T6 | Recover | Any worker or command | SELECT expired … FOR UPDATE SKIP LOCKED; UPDATE; INSERT abandoned attempts; settle | The claimed rows plus messages | Milliseconds |
| T7 | Inbox ingest | HTTP request | INSERT … ON CONFLICT / ON DUPLICATE KEY | One row | Milliseconds |
| T8 | Inbox process | Inbox worker | SELECT inbox row FOR UPDATE (lease check); **host processor writes**; UPDATE processed; INSERT attempt | The inbox row plus the host's rows | The processor's duration |
| T9 | Inbox failure | Inbox worker | Conditional UPDATE → pending / dead_lettered; INSERT attempt | One row | One statement |
| T10 | Replay / discard | Operator | UPDATE dead letters (bounded batch); INSERT audit rows | The batch | Bounded by `--limit` |
| T11 | Prune | Operator / scheduler | DELETE children, then parents, in batches of `--chunk` | The batch | Bounded by `--chunk` |
| T12 | Circuit probe acquire | Worker | Conditional UPDATE on the breaker row | One row | One statement |

**Global lock order** (prevents deadlocks): `webhook_endpoints` → `outbox_deliveries` → `outbox_attempts` → `outbox_circuit_breakers` → `outbox_messages`. Only endpoint-management transactions lock endpoint rows. The recording transaction (T1) reads endpoints without locks and inserts the message before its deliveries. This is safe because new rows are invisible to other transactions until commit, and the only existing row T1 can lock (an idempotency duplicate) leads to no further inserts. For the inbox: `inbox_messages` → host tables → `outbox_messages`/`outbox_deliveries` (when the processor records outbound messages). Any new code path must follow this order or document why it cannot deadlock.

## Related documents

[schema-specification](schema-specification.md) · [data-dictionary](data-dictionary.md) · [entity-relationship](entity-relationship.md) · [indexes-and-constraints](indexes-and-constraints.md) · [postgresql-strategy](postgresql-strategy.md) · [mysql-strategy](mysql-strategy.md) · [migration-strategy](migration-strategy.md)
