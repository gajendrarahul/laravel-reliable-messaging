# Message Lifecycle and State Machines (Authoritative)

Every transition below lists its **trigger**, **guard** (the SQL `WHERE` that makes it safe), **side effects** and **transaction** (from the transaction catalog in [database-overview](../database/database-overview.md)). A transition that is not listed here is a bug.

## 1. Outbox message

```mermaid
stateDiagram-v2
    [*] --> pending: recorded with ≥1 delivery (T1)
    [*] --> no_destinations: recorded with 0 deliveries (T1)
    pending --> completed: settle - all deliveries delivered|cancelled
    pending --> dead_lettered: settle - none pending/in_flight, ≥1 dead_lettered
    dead_lettered --> pending: delivery replayed (T10)
    dead_lettered --> completed: last dead delivery discarded (T10 settle)
    completed --> [*]
    no_destinations --> [*]
```

**Settle procedure.** It runs at the end of T4, T6 and T10 for every affected `message_id`, after the delivery updates and under the global lock order:
```
SELECT id, status FROM outbox_messages WHERE id = :mid FOR UPDATE;
SELECT status, COUNT(*) FROM outbox_deliveries WHERE message_id = :mid GROUP BY status;
-- compute: any pending|in_flight → 'pending'; else any dead_lettered → 'dead_lettered'; else 'completed'
UPDATE outbox_messages SET status = :new, completed_at = CASE WHEN :new='completed' THEN db_now() ELSE NULL END,
       updated_at = db_now() WHERE id = :mid AND status <> :new;
```
Locking the message row serializes sibling completions. Under READ COMMITTED, the second sibling's count then sees the first one's committed delivery state (see [mysql-strategy](../database/mysql-strategy.md#isolation)). A recovery sweep also settles messages that are `pending` with no non-terminal deliveries, as a safety net (see [recovery-architecture](recovery-architecture.md)).

## 2. Outbox delivery

```mermaid
stateDiagram-v2
    [*] --> pending: planned in T1 (available_at = recorded_at)
    pending --> in_flight: claim (T2)
    in_flight --> pending: release/defer - no attempt consumed (T5)
    in_flight --> in_flight: begin-attempt (T3) attempt_count+1, lease renewed
    in_flight --> delivered: 2xx (T4)
    in_flight --> pending: retryable failure, attempts remain (T4)
    in_flight --> dead_lettered: non-retryable failure OR attempts exhausted (T4)
    in_flight --> pending: lease expired, attempt not started (T6)
    in_flight --> pending: lease expired, attempt started, attempts remain (T6, abandoned)
    in_flight --> dead_lettered: lease expired, attempt started, attempts exhausted (T6)
    in_flight --> dead_lettered: held back for too long, no attempt
    pending --> cancelled: endpoint archived (archive txn)
    in_flight --> cancelled: endpoint found archived before the attempt begins
    dead_lettered --> pending: operator replay (T10)
    dead_lettered --> cancelled: operator discard (T10)
    delivered --> [*]
    cancelled --> [*]
```

| Transition | Guard | Writes |
|---|---|---|
| claim | `status='pending' AND available_at<=db_now()`, row lock with SKIP LOCKED | `status='in_flight'`, new `lease_token`, `lease_expires_at=db_now()+lease_seconds`, `leased_by`, `claimed_at`, `attempt_started_at=NULL` |
| begin-attempt | `id=? AND lease_token=? AND status='in_flight'` | `attempt_count+1`, `attempt_started_at`, `last_attempt_at`, `lease_expires_at` renewed, `deferred_since=NULL` |
| release (shutdown or unstarted) | `id=? AND lease_token=? AND status='in_flight' AND attempt_started_at IS NULL` | `status='pending'`, lease columns NULL, `available_at` unchanged |
| defer (circuit open, probe held elsewhere, endpoint disabled) | same as release | `status='pending'`, lease NULL, `available_at = defer_until`, `deferral_count+1`, `deferred_since` if not set. Refused once `deferred_since` is `delivery.max_deferral_seconds` old, except while a probe is out. |
| expire (the refused defer) | same as release, plus `deferred_since + max_deferral_seconds <= db_now()` | `status='dead_lettered'`, `dead_lettered_at`, lease NULL, `last_failure_code='deferral_expired'`. No attempt row. Settle. |
| delivered | `id=? AND lease_token=? AND status='in_flight' AND attempt_started_at IS NOT NULL` | `status='delivered'`, `delivered_at`, lease NULL, `last_http_status`, failure columns NULL. INSERT attempt `delivered`. Breaker success. Settle. |
| retry | same as delivered, plus RetryPolicy returns `retry` | `status='pending'`, `available_at = db_now() + delay`, lease NULL, `last_failure_*`. INSERT attempt (`*_failure`, `next_available_at`). Breaker failure if transient. |
| dead-letter | same as delivered, plus RetryPolicy returns `dead_letter` | `status='dead_lettered'`, `dead_lettered_at`, lease NULL. INSERT attempt. Breaker failure if transient. Settle. |
| recover unstarted | `status='in_flight' AND lease_expires_at<db_now() AND attempt_started_at IS NULL` (SKIP LOCKED) | Same as release. Emits `DeliveryLeaseExpired`. |
| recover abandoned | `status='in_flight' AND lease_expires_at<db_now() AND attempt_started_at IS NOT NULL` (SKIP LOCKED) | INSERT attempt `abandoned` (number = `attempt_count`, class transient, `worker_id = leased_by`), then retry or dead-letter per RetryPolicy. Breaker is **not** updated (the cause is unknown). Settle. |
| cancel on archive | `endpoint_id=? AND status='pending'` | `status='cancelled'`, `cancelled_at`. Rows that are `in_flight` finish normally. A later retry of them sees the archived endpoint and cancels. Settle. |
| cancel when found archived | `id=? AND lease_token=? AND status='in_flight' AND attempt_started_at IS NULL` | `status='cancelled'`, `cancelled_at`, lease NULL. No attempt row. Settle. |
| replay | `status='dead_lettered'` + filters; the endpoint is not archived | `status='pending'`, `available_at = db_now() + spread offset`, `max_attempts = attempt_count + budget`, `replay_count+1`, `dead_lettered_at=NULL`, `deferred_since=NULL`. Audit row. Settle. |
| discard | `status='dead_lettered'` + filters | `status='cancelled'`, `cancelled_at`. Audit row. Settle. |

**Endpoint archived or disabled at send time.** The pipeline loads the endpoint after claiming. If `archived_at IS NOT NULL`, the delivery goes to `cancelled` (failure code `endpoint_archived`, no attempt recorded, settle). If `enabled = false`, it is deferred by `delivery.endpoint_disabled_defer_seconds` (no attempt consumed), until it has waited for `delivery.max_deferral_seconds`.

**Exhaustion rule.** After an attempt fails, the delivery is dead-lettered when `attempt_count >= max_attempts` or the failure class is not `transient`. Otherwise it is retried.

## 3. Inbox message

```mermaid
stateDiagram-v2
    [*] --> pending: verified & stored (T7) → HTTP 202
    pending --> pending: duplicate receipt (duplicate_count+1) → HTTP 202
    pending --> processing: claim (T2-inbox)
    processing --> processing: begin-attempt
    processing --> processed: processor succeeded, committed with business writes (T8)
    processing --> skipped: no processor & policy=skip (T8)
    processing --> pending: transient failure, attempts remain (T9)
    processing --> dead_lettered: permanent failure / exhausted / no processor & policy=dead_letter (T9)
    processing --> pending: lease expired, attempts remain (recovery)
    processing --> dead_lettered: lease expired, attempts exhausted (recovery)
    dead_lettered --> pending: operator replay
    dead_lettered --> skipped: operator discard
    processed --> [*]
    skipped --> [*]
```

Guards mirror the delivery guards, with `status='processing'` in place of `in_flight`. The success path (T8) is special: the lease check, the host's business writes and the status update are **one transaction** that holds a `FOR UPDATE` lock on the inbox row (see [idempotency](../reliability/idempotency.md#inbox-idempotency)). Duplicate receipts in any status only increment `duplicate_count`. They never change status and never trigger reprocessing.

## 4. Circuit breaker

The authoritative state machine and transition table are in [circuit-breaker](../reliability/circuit-breaker.md#state-machine). Summary: `closed` → `open` after `failure_threshold` consecutive transient failures. `open` → `half_open` when a worker acquires the probe after `next_probe_at`. `half_open` → `closed` on a probe success, or back to `open` on a probe transient failure, with the cooldown doubled up to `max_open_seconds`.

## 5. Endpoint

`active (enabled)` ⇄ `disabled` (`enabled=false`). Either state can move to `archived` (`archived_at` set, irreversible in v1.0). Every change increments `config_version` and writes `messaging_audit_log`. Archiving cancels `pending` deliveries in the same transaction.

## 6. Attempt rows

Insert-only. Exactly one row per `(delivery_id, attempt_number)`. The row is written either by the worker that owns the lease (T4) or by recovery (T6, `abandoned`), never by both. The unique key enforces this, and the stale-worker rule makes the worker write nothing when its conditional update matched zero rows.
