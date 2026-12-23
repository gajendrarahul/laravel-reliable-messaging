# Recovery Architecture

LRM assumes that any process can die at any instruction. Recovery is **idempotent, leaderless and database-driven**: any worker or the `outbox:recover-expired` command can run it at any time, concurrently with others.

## Failure points and their recovery

| # | Crash point | State left behind | Recovery |
|---|---|---|---|
| R1 | Host crashes before COMMIT of T1 | Nothing (rolled back) | None needed. The business data is absent as well. |
| R2 | Host crashes after COMMIT, before the `afterCommit` wake-up | Committed `pending` deliveries, no wake-up signal | Workers poll (`poll_max_sleep_ms`) and find them. The wake-up is only an optimization. |
| R3 | Worker crashes inside T2 (claim) | Transaction rolled back by the database | None. The rows stay `pending`. |
| R4 | Worker crashes after T2, before begin-attempt | `in_flight`, `attempt_started_at IS NULL` | Lease expiry → **release** (no attempt consumed, `DeliveryLeaseExpired`) |
| R5 | Worker crashes after begin-attempt, before or during HTTP | `in_flight`, `attempt_started_at` set | Lease expiry → `abandoned` attempt row → RetryPolicy (retry or dead-letter) |
| R6 | Worker crashes after the HTTP response, before T4 commits | Same as R5 | Same as R5. The receiver may get a duplicate (documented). |
| R7 | Worker crashes inside T4 | T4 rolled back, so the same as R5 | Same as R5 |
| R8 | Database connection lost mid-pipeline | Worker gets a `QueryException` | The worker discards its in-memory state for that item, reconnects (Laravel `reconnect()`), and continues with the next claim. The item is recovered through R4/R5 after the lease expires. |
| R9 | Database failover (primary change) | In-flight transactions aborted | Same as R8. Asynchronous replicas may lose the last commits: an LRM delivery that was committed but not replicated could be lost together with its business data, which is consistent. |
| R10 | Inbox: crash after T7 commit, before 202 is sent | Row stored | The sender retries and gets 202 duplicate. Processing happens once. |
| R11 | Inbox: worker crashes inside T8 | T8 rolled back, including the business writes | Lease expiry → `abandoned` attempt → retry. Business effects happen once. |
| R12 | Message settle missed (bug or crash between transactions) | `outbox_messages.status='pending'` with no non-terminal deliveries | The **settle sweep** (below) |
| R13 | Missing breaker row | Endpoint without a breaker | Completion upserts the breaker row (see circuit-breaker) |

## Lease expiration and recovery procedure

The worker loop runs this every `delivery.recovery_interval_seconds` (default 30), and `outbox:recover-expired` runs it on demand:

```
BEGIN (READ COMMITTED)
  SELECT id, attempt_started_at, attempt_count, max_attempts, leased_by, message_id, endpoint_id
  FROM outbox_deliveries
  WHERE status = 'in_flight' AND lease_expires_at < db_now()
  ORDER BY lease_expires_at
  LIMIT :recovery_batch          -- default 100
  FOR UPDATE SKIP LOCKED;
  for each row:
    if attempt_started_at IS NULL:
        UPDATE … SET status='pending', lease_*=NULL, claimed_at=NULL WHERE id=? AND status='in_flight'
    else:
        INSERT outbox_attempts (attempt_number=attempt_count, outcome='abandoned',
                                failure_class='transient', failure_code='lease_expired', worker_id=leased_by)
        decision = RetryPolicy.decide(attempt_count, max_attempts, transient, retryAfter=null)
        UPDATE … SET status = decision.status, available_at = db_now()+decision.delay, lease_*=NULL, …
  settle(affected message_ids)
COMMIT
emit events after commit: DeliveryLeaseExpired (+ DeliveryRetryScheduled | DeliveryDeadLettered)
```

- `SKIP LOCKED` lets two recoverers run at once without contention. It also skips a row whose owner is **right now** in its T4 transaction holding the row lock, even if the lease just expired. The owner's T4 then commits normally.
- Recovery never touches the breaker, because the cause of an abandoned attempt is unknown and counting it would let worker crashes trip endpoints.
- The inbox follows the same procedure on `inbox_messages` (`status='processing'`). A row whose processing transaction T8 is still running holds its row lock, so recovery skips it.

## Settle sweep

Each recovery run also executes, for up to 100 messages:
```
SELECT m.id FROM outbox_messages m
WHERE m.status = 'pending' AND m.recorded_at < db_now() - INTERVAL '5 minutes'
  AND NOT EXISTS (SELECT 1 FROM outbox_deliveries d WHERE d.message_id = m.id AND d.status IN ('pending','in_flight'))
LIMIT 100 FOR UPDATE SKIP LOCKED
```
Then it settles each one. On a healthy system this returns nothing. A non-zero count is logged at WARNING and counted in `messaging_settle_repairs_total`, because it means a code path skipped settle. To keep the query cheap, it is bounded to messages older than 5 minutes and limited to 100 rows. It runs in every recovery cycle, whatever the size of the tables (I-39).

## Stale workers

A worker is stale once its lease has been recovered. All of its conditional writes then match 0 rows. The worker:
1. Does **not** insert an attempt row. The recoverer already inserted the `abandoned` row for that `attempt_number`. If the stale worker reached T4 before recovery, it would not be stale.
2. Emits `StaleLeaseResultDiscarded` with the outcome it observed, logs a WARNING with `delivery_id`, `attempt` and `outcome`, and increments `messaging_stale_results_discarded_total`.
3. Continues with its next item.

Frequent stale results mean that `lease_seconds` is too short for the real request durations or that the batch size is too large. The runbook covers this.

## Recovery diagrams

See [lease-management](../reliability/lease-management.md#lease-expiration-and-recovery) for the sequence diagram and [dead-letter-management](../reliability/dead-letter-management.md#replay-sequence) for operator-driven recovery.
