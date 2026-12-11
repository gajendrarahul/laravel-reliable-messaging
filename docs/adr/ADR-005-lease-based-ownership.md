# ADR-005: Lease-based ownership with conditional writes

| Field | Value |
|---|---|
| Number | ADR-005 |
| Title | Lease-based ownership with conditional writes |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Network I/O must not run while row locks are held (it could last seconds), but ownership must survive past the claim transaction.

## Problem statement

How is a delivery owned during processing, and how are crashed or stalled workers handled without corrupting state?

## Options considered

- A. Leases: token + expiry on the row; every write conditional on the token; database-time expiry; recovery by anyone
- B. Hold the row lock for the whole delivery
- C. Heartbeat table with worker liveness

## Decision

Option A, with *begin-attempt* (lease renewal + attempt increment right before I/O) and `attempt_started_at` to tell unstarted leases from abandoned ones.

## Detailed technical reasoning

Holding locks across I/O ties up connections and makes the lock duration depend on the slowest endpoint. Leases move ownership into data. Conditional writes (`WHERE lease_token = ?`) make stale workers harmless, because their writes match zero rows. Database time removes clock-skew issues between workers. Renewing the lease at begin-attempt decouples batch claiming from per-item I/O duration. Recording `attempt_started_at` lets recovery release items that were never started without charging an attempt, while items that were started are counted as abandoned attempts, which bounds poison messages that crash workers.

## Advantages

- No locks during I/O
- Crash recovery without coordination
- Stale writes are impossible

## Disadvantages

- Recovery latency equals the lease length
- An extra UPDATE per attempt (begin-attempt)

## Operational consequences

Tune `lease_seconds` against timeouts (validated). Stale-result metrics indicate a mis-tuned lease.

## Security implications

Lease tokens are random UUIDv4 values and are never fully logged.

## Database implications

About 4 row updates per successful delivery (claim, begin, complete, and settle on the message).

## Alternatives rejected

- Locks across I/O
- Heartbeat tables: more writes and more failure modes

## Related ADRs

- ADR-004
- ADR-002
- ADR-008
