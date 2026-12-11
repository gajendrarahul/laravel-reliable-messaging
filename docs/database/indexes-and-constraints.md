# Indexes and Constraints

Each index below exists for a specific query. If a query is not listed here, it must not get an index without a new entry in this document and a benchmark (P11).

## 1. `outbox_messages`

| Index | Engine | Serves | Query |
|---|---|---|---|
| `pk (id)` | both | Lookups by message id | `WHERE id = ?` |
| `uq_outbox_messages_idempotency (tenant_id, producer, idempotency_key)` | PostgreSQL: partial `WHERE idempotency_key IS NOT NULL`. MySQL: plain unique | Idempotent recording | `INSERT … ON CONFLICT` / `ON DUPLICATE KEY` |
| `ix_outbox_messages_aggregate (tenant_id, aggregate_type, aggregate_id, recorded_at)` | both | Operator question "what was emitted for order 123?" (`DeadLetterManager`, support) | `WHERE tenant_id=? AND aggregate_type=? AND aggregate_id=? ORDER BY recorded_at` |
| `ix_outbox_messages_prune (status, completed_at)` | both | Pruning | `WHERE status IN ('completed','no_destinations') AND completed_at < ? LIMIT n` |

## 2. `webhook_endpoints`

| Index | Serves |
|---|---|
| `uq_webhook_endpoints_name (tenant_id, name)` | Unique names, and lookup by name in the API and commands |
| `ix_webhook_endpoints_planning (tenant_id, archived_at)` | The planning query run in **every** recording transaction: `WHERE tenant_id=? AND archived_at IS NULL` (disabled endpoints are still planned; their deliveries are deferred at send time, see message-lifecycle §2) |

> Planning includes disabled endpoints (`enabled = false`) so that temporarily disabling an endpoint does not lose events. Archived endpoints are excluded.

## 3. `outbox_deliveries` (hot table)

| Index | PostgreSQL | MySQL | Serves |
|---|---|---|---|
| Claim | `ix_deliveries_claim ON (available_at) WHERE status = 'pending'` | `ix_deliveries_claim (status, available_at)` | `WHERE status='pending' AND available_at <= now ORDER BY available_at LIMIT n FOR UPDATE SKIP LOCKED` |
| Recovery | `ix_deliveries_lease ON (lease_expires_at) WHERE status = 'in_flight'` | `ix_deliveries_lease (status, lease_expires_at)` | `WHERE status='in_flight' AND lease_expires_at < now` |
| Dead-letter listing | `ix_deliveries_dlq ON (tenant_id, dead_lettered_at) WHERE status = 'dead_lettered'` | `ix_deliveries_dlq (tenant_id, status, dead_lettered_at)` | DLQ inspection and replay filters |
| Endpoint operations | `ix_deliveries_endpoint (endpoint_id, status)` | same | Cancel on archive; per-endpoint status in `outbox:status --endpoint`; the FK index on MySQL |
| Message fan-out | `uq_outbox_deliveries_message_endpoint (message_id, endpoint_id)` | same | Planning uniqueness, settle query (`WHERE message_id=?`), the FK index |

Why partial indexes on PostgreSQL: the claim index then holds only eligible rows. Delivered rows, which are most of the table, never bloat it. MySQL has no partial indexes, so the composite indexes put `status` first. Equality on `status` followed by a range on `available_at` is a single index range scan.

**Tenant-pinned workers (shared database).** `outbox:work --tenant=X` adds `AND tenant_id = ?`. With the global indexes this filters inside the range scan. That is acceptable while tenant X has a meaningful share of the backlog. If a deployment pins workers to small tenants on a very large shared table, add the optional index `(tenant_id, available_at) WHERE status='pending'` (PostgreSQL) or `(tenant_id, status, available_at)` (MySQL) using the published optional migration `add_tenant_claim_index`. It is not created by default.

## 4. `outbox_attempts`

`uq_outbox_attempts_delivery_number (delivery_id, attempt_number)` serves the FK, history reads (`WHERE delivery_id=? ORDER BY attempt_number`) and the at-most-once insertion guarantee. No time index: pruning deletes by `delivery_id` in batches.

## 5. `inbox_messages`

| Index | PostgreSQL | MySQL | Serves |
|---|---|---|---|
| Idempotency | `uq_inbox_messages_idempotency (tenant_id, source, idempotency_key)` | same | Deduplication at ingest |
| Claim | `ix_inbox_claim ON (available_at) WHERE status='pending'` | `(status, available_at)` | Inbox worker claim |
| Recovery | `ix_inbox_lease ON (lease_expires_at) WHERE status='processing'` | `(status, lease_expires_at)` | Lease recovery |
| DLQ | `ix_inbox_dlq ON (tenant_id, dead_lettered_at) WHERE status='dead_lettered'` | `(tenant_id, status, dead_lettered_at)` | `inbox:retry-dead-letters` filters |
| Prune | `ix_inbox_prune ON (processed_at) WHERE status IN ('processed','skipped')` | `(status, processed_at)` | `inbox:prune` |

## 6. Other tables

- `inbox_attempts`: `uq_inbox_attempts_message_number`.
- `outbox_circuit_breakers`: the PK only.
- `messaging_audit_log`: `ix_audit_subject`, `ix_audit_tenant_time`.

## 7. Constraint catalog (both engines)

| Constraint | Purpose | Verified by |
|---|---|---|
| CHECK status vocabularies | Rejects typos and invalid states at the database layer | Integration test that inserts an invalid status and expects an error on both engines |
| CHECK lease coherence (`in_flight`/`processing` ⇔ token not NULL) | Makes "leased but tokenless" impossible | Integration test |
| UNIQUE `(message_id, endpoint_id)` | Planning determinism and idempotency | Test that planning twice yields the same rows |
| UNIQUE `(delivery_id, attempt_number)` | One history row per attempt. A stale worker cannot add a duplicate. | Concurrency test (stale worker versus recovery) |
| UNIQUE idempotency keys | Producer and inbound deduplication | Concurrency test: 20 parallel identical recordings/ingests yield exactly 1 row |
| FKs RESTRICT | No orphaned deliveries or attempts | Prune test (children-first order) |

MySQL `CHECK` enforcement starts at 8.0.16, which is below the certified floor, so CHECKs are relied on. On MySQL, `CHECK` cannot reference other tables, and none of these do.
