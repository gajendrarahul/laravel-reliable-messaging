# Lease Management

A lease is LRM's unit of ownership. Row locks are held only for the milliseconds of a claim (T2). From then on, ownership is the triple `(lease_token, lease_expires_at, leased_by)` stored on the row, and **every** write is conditional on the token.

## Lease lifecycle per item

| Step | Statement | Lease effect |
|---|---|---|
| Claim (T2) | Batch UPDATE → `in_flight` | New token, `expires = db_now() + lease_seconds` |
| Gates (endpoint, circuit) | reads only | none |
| Begin-attempt (T3) | Conditional UPDATE | **Renewed**: `expires = db_now() + lease_seconds`, and `attempt_started_at` set |
| I/O | none | Must finish before expiry: `connect + timeout ≤ lease_seconds − margin` |
| Complete (T4) / Release (T5) | Conditional UPDATE | Token cleared |

## Timing constraints

```
effective_connect + effective_timeout + lease_safety_margin ≤ lease_seconds
```
- It is validated globally at boot and per endpoint when the endpoint is saved ([concurrency-model](../architecture/concurrency-model.md#lease-timing)).
- **Runtime clamp:** if configuration changed after an endpoint was saved (for example `lease_seconds` was lowered), the pipeline clamps `timeout = lease_seconds − margin − connect` (minimum 1 s) and logs a WARNING `endpoint_timeout_clamped` once per endpoint per worker. This guarantees that a lease cannot expire during I/O because of configuration drift.
- Database time decides expiry and worker time decides I/O timeouts. Clock skew between the worker and the database does not matter, because both intervals are relative: the worker times out by its own monotonic clock well before the database-time lease expires, provided the margin (30 s) exceeds any plausible stall between begin-attempt and the start of I/O.

## Inbox leases

`inbox.lease_seconds` (default 300) bounds the processor's runtime. While a processor runs, T8 holds a `FOR UPDATE` lock on the inbox row, and recovery's `SKIP LOCKED` skips that row even if the lease has expired. A **live** slow processor is therefore never double-processed. The lease only matters when the worker died. Then its connection closed, the database rolled back T8 and released the lock, and recovery proceeds. Processors that legitimately take longer than the lease still complete correctly. They only delay recovery of genuinely crashed peers. LRM logs a WARNING `inbox_lease_exceeded` when a processor finishes after its lease expired.

## Lease expiration and recovery

```mermaid
sequenceDiagram
    autonumber
    participant WA as Worker A (dies)
    participant DB
    participant WB as Worker B (recovery)
    participant WC as Worker C (re-claim)
    WA->>DB: claim d1 → in_flight, token tA, expires T+60
    WA->>DB: begin-attempt d1 (attempt 3, expires T+60 renewed)
    WA->>WA: HTTP POST … process killed (SIGKILL / OOM / host loss)
    Note over DB: d1 stays in_flight; nobody may touch it until expiry
    WB->>DB: (T+61) BEGIN; SELECT … WHERE status='in_flight' AND lease_expires_at < now FOR UPDATE SKIP LOCKED
    DB-->>WB: d1 (attempt_started_at NOT NULL)
    WB->>DB: INSERT outbox_attempts(d1, #3, abandoned, lease_expired, worker=A)
    WB->>WB: RetryPolicy.decide(attempt 3 of 12, transient) → retry in 14 s
    WB->>DB: UPDATE d1 SET status='pending', available_at=now+14s, token=NULL; settle(m1); COMMIT
    WB-->>WB: emit DeliveryLeaseExpired, DeliveryRetryScheduled
    WC->>DB: (T+75) claim d1 → in_flight, token tC
    WC->>DB: begin-attempt d1 → attempt 4
    Note over WA: if A had only been paused (GC/VM stall) and resumes:
    WA->>DB: T4 UPDATE d1 … WHERE lease_token = tA → 0 rows
    WA-->>WA: StaleLeaseResultDiscarded (no attempt row, no state change)
```

## Tuning guide

| Symptom | Likely cause | Action |
|---|---|---|
| `messaging_stale_results_discarded_total` rising | Lease too short for real I/O plus local batch wait | Lower `--batch`, raise `lease_seconds`, lower endpoint timeouts |
| Many `DeliveryLeaseExpired` with `attemptStarted=false` | Workers claim more than they process before expiry (large batch, slow endpoints) | Lower `--batch` |
| Recovery latency too high after crashes | Lease too long | Lower `lease_seconds`, but keep the constraint above |
| Expired leases piling up (health WARNING) | No recovery running (all workers down and no scheduled command) | Schedule `outbox:recover-expired` every minute |

## Verification

- `LeaseRenewalTest`: begin-attempt renews the lease. Advancing database time past the original expiry but before the renewed one leaves recovery with nothing to do.
- `StaleWorkerTest`, `AbandonedAttemptTest` ([concurrency-model](../architecture/concurrency-model.md)).
- `InboxLiveSlowProcessorTest`: a processor sleeps past `lease_seconds` while recovery runs concurrently. Assert no second processing and exactly one `processed` attempt.
- Time control in integration tests: LRM statements use database time, so tests move time by rewriting the rows' `lease_expires_at` / `available_at` into the past instead of mocking clocks (documented in [integration-testing](../testing/integration-testing.md)).
