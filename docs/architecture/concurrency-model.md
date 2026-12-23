# Concurrency Model

LRM coordinates any number of worker processes, on any number of hosts, through the database alone. There is no leader, no coordinator, and no Redis lock.

## Invariants

| ID | Invariant | Mechanism | Verified by (P4/P11 test) |
|---|---|---|---|
| C1 | A pending delivery is claimed by at most one worker at a time | `FOR UPDATE SKIP LOCKED` + `status` change inside the claim transaction | `ClaimExclusivityTest`: 8 OS processes × 2,000 deliveries, every id claimed exactly once per lease generation |
| C2 | No network I/O happens while a row lock is held | The claim transaction commits before the pipeline starts. Begin-attempt is autocommit. A transaction that a listener left open is rolled back before the next stage (`TransactionGuard`). | `HttpDeliverySuccessTest`: a transport that records `transactionLevel()` when it is called; `ListenerLeavesTransactionOpenTest` |
| C3 | A worker that lost its lease cannot change state | Every write is conditional on `lease_token` | `StaleWorkerTest`: lease forced to expire, recovered and re-claimed, then the old worker completes and 0 rows change |
| C4 | Each attempt is recorded once | UNIQUE `(delivery_id, attempt_number)` + C3 | `AbandonedAttemptTest` |
| C5 | Concurrent completions of sibling deliveries settle their message correctly | Message row `FOR UPDATE` in settle + READ COMMITTED | `SettleRaceTest`: 50-endpoint fan-out, 10 workers, the message ends `completed` |
| C6 | Only one half-open probe per endpoint | Conditional update of `probe_token` | `ProbeExclusivityTest` |
| C7 | Deadlock freedom | Global lock order (endpoints → deliveries → attempts → breakers → messages) | Soak test with a deadlock counter of 0 (`lock_deadlocks` in `information_schema.innodb_metrics` / `pg_stat_database.deadlocks`) |

## Distributed claiming

```mermaid
sequenceDiagram
    autonumber
    participant W1 as Worker A
    participant W2 as Worker B
    participant DB as DB (outbox_deliveries)
    par Worker A claims
        W1->>DB: BEGIN (READ COMMITTED)
        W1->>DB: SELECT id … WHERE status='pending' AND available_at<=now ORDER BY available_at LIMIT 10 FOR UPDATE SKIP LOCKED
        DB-->>W1: rows d1..d10 (now locked by A)
    and Worker B claims at the same moment
        W2->>DB: BEGIN
        W2->>DB: SELECT … FOR UPDATE SKIP LOCKED LIMIT 10
        DB-->>W2: rows d11..d20 (d1..d10 skipped, not waited on)
    end
    W1->>DB: UPDATE d1..d10 SET status='in_flight', lease_token=tA, lease_expires_at=now+60s
    W1->>DB: COMMIT (locks released, ownership now = lease)
    W2->>DB: UPDATE d11..d20 SET status='in_flight', lease_token=tB …
    W2->>DB: COMMIT
    Note over W1,W2: Network I/O starts only after COMMIT.<br/>Ownership is enforced by lease_token, not by locks.
    W1->>DB: UPDATE d1 SET attempt_count+1, lease renewed WHERE id=d1 AND lease_token=tA (begin-attempt)
    W1->>W1: HTTP POST (no DB locks held)
    W1->>DB: BEGIN; UPDATE d1 … WHERE id=d1 AND lease_token=tA AND status='in_flight'; INSERT attempt; COMMIT
```

## Lease timing

```
lease_seconds ≥ connect_timeout + timeout + lease_safety_margin
        60    ≥        5        +   15    +        30          ✔
```
- The boot-time `ConfigValidator` checks the global defaults and rejects a violation with `InvalidConfiguration`. Worker commands then exit with code 2.
- Per-endpoint overrides are validated **when the endpoint is saved**: `EndpointManager` rejects any `connect_timeout_seconds + timeout_seconds + lease_safety_margin > delivery.lease_seconds` with `InvalidEndpointConfiguration`. The schema ranges (1..60 and 1..30) are absolute limits. The lease-derived limit is usually tighter. Raise `delivery.lease_seconds` to allow longer timeouts.
- Begin-attempt renews the lease immediately before I/O. A claimed batch therefore only needs the lease to cover the *wait* in the local batch until each item is reached. Items whose lease expires while waiting are recovered by others. When this worker reaches such an item, begin-attempt affects 0 rows and the item is skipped. This is correct, but wasteful if `batch_size × per-request time` is much larger than `lease_seconds`. Guidance: keep `batch_size ≤ lease_seconds / (timeout + connect_timeout)` for slow-endpoint workloads. With the defaults, 60/20 gives 3, while the default batch is 10 and optimized for fast endpoints. Tune per deployment. [lease-management](../reliability/lease-management.md) has the full analysis.

## Worker process model

- One PHP process = one database connection per tenant connection in use, and sequential processing of its claimed batch (OD-09).
- Scale horizontally by running more processes (Supervisor, systemd, Kubernetes). No per-process limit is assumed beyond database connection capacity.
- Signals: `SIGTERM`/`SIGINT` set a stop flag. The worker finishes the in-progress attempt (bounded by the timeout), **releases** unstarted leased items (T5, no attempt consumed) and exits 0. `SIGKILL` leaves leases to expire. Recovery handles them.
- `pcntl` is optional. Without it, the stop conditions are `--max-time`, `--max-jobs` and `--memory`.

## Fairness and starvation

- **Within a tenant or shared table:** ordering by `available_at` is approximately FIFO among eligible rows. Retries scheduled far in the future do not block new deliveries.
- **Across tenants (shared database):** there is no fairness guarantee in v1.0 (OD-08). Mitigation: `--tenant` pinned worker pools.
- **Across tenants (separate databases):** workers iterate tenants round-robin and claim at most `batch_size` per tenant per cycle, which bounds starvation to one cycle.
- **Hot endpoint:** an open circuit defers that endpoint's deliveries without occupying workers. A slow but healthy endpoint occupies workers for up to `timeout_seconds` per delivery. Operators can lower its per-endpoint timeout.

## What is not guaranteed

- Ordering (ADR-014): two deliveries of the same aggregate can run concurrently on different workers.
- Exactly-once (ADR-002): a crash after the HTTP response but before T4 commits leads to a retry, so the receiver sees a duplicate `webhook-id`.
