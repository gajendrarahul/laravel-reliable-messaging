# ADR-003: The database as the sole durable authority

| Field | Value |
|---|---|
| Number | ADR-003 |
| Title | The database as the sole durable authority |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Laravel applications often have Redis available, and many queue systems keep state there.

## Problem statement

Which system is authoritative for message durability, ownership, retry scheduling, dead letters and idempotency?

## Options considered

- A. The relational database only
- B. Redis for leases and scheduling, the database for payloads
- C. Laravel's queue backend as the delivery authority

## Decision

Option A. Every state that matters for correctness lives in the database: status, lease token and expiry, `available_at`, attempts, dead letters, idempotency keys, circuit state.

## Detailed technical reasoning

Splitting authority between Redis and the database creates two sources of truth that can diverge, for example when Redis is flushed, fails over asynchronously, or is evicted under memory pressure. Atomic recording (ADR-001) already places the message in the database, so keeping its lifecycle there avoids distributed coordination. Database row locks plus SKIP LOCKED give efficient multi-worker coordination (ADR-004).

## Advantages

- One source of truth
- Backups and point-in-time recovery cover all messaging state
- No dependency on Redis availability

## Disadvantages

- More write load on the primary database
- Polling latency without the optional wake-up

## Operational consequences

Database capacity planning must include LRM's write rate (about 4 updates per delivery). Workers must connect to the primary.

## Security implications

Messaging state is protected by database access controls. There is no second store to secure.

## Database implications

Update-heavy hot tables. Partial indexes on PostgreSQL. Autovacuum tuning guidance.

## Alternatives rejected

- Redis leases: divergence risk
- Queue backend: durability depends on the driver

## Related ADRs

- ADR-004
- ADR-005
- ADR-016
