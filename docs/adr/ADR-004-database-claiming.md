# ADR-004: Claiming with FOR UPDATE SKIP LOCKED and no unsafe fallback

| Field | Value |
|---|---|
| Number | ADR-004 |
| Title | Claiming with FOR UPDATE SKIP LOCKED and no unsafe fallback |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Many workers on many hosts must take disjoint sets of eligible deliveries without blocking each other.

## Problem statement

Which claiming mechanism is safe and efficient on both PostgreSQL and MySQL, and what happens on servers that lack it?

## Options considered

- A. `SELECT … FOR UPDATE SKIP LOCKED` in a short transaction followed by a lease UPDATE
- B. Optimistic `UPDATE … WHERE status='pending' LIMIT n` with a random worker token, then SELECT by token
- C. Advisory locks
- D. Plain `FOR UPDATE` (blocking)

## Decision

Option A on both engines (PostgreSQL ≥ 9.5, MySQL ≥ 8.0.1), with engine-specific SQL. At startup a capability check refuses servers without SKIP LOCKED, MariaDB (OD-03), MySQL with statement-based binlog, read-only servers, and missing claim indexes. **There is no fallback implementation.**

## Detailed technical reasoning

SKIP LOCKED makes concurrent claimers skip rows that are locked by others instead of waiting, which gives near-linear scaling of claimers without deadlocks on the candidate set. Option B is correct only with careful isolation reasoning, contends heavily on the same first rows under MySQL (UPDATE with LIMIT and ORDER BY locks the rows it scans), and makes ordering and indexing harder to reason about. Advisory locks are engine-specific with different semantics. Blocking `FOR UPDATE` serializes workers. A silent fallback would make correctness depend on the server version without the operator knowing, which the brief explicitly forbids.

## Advantages

- Workers never block each other on claims
- Simple SQL with index-backed scans
- Identical behavior on both engines

## Disadvantages

- Older or MariaDB servers are unsupported
- MySQL needs 3 statements per claim (no RETURNING)

## Operational consequences

Workers exit with code 3 on unsupported servers, and health reports CRITICAL. Operators must use ROW binlog format.

## Security implications

None directly. Refusal prevents silent data corruption.

## Database implications

Claim indexes are mandatory and verified at startup. MySQL claims run at READ COMMITTED to avoid gap locks.

## Alternatives rejected

- Optimistic UPDATE LIMIT: contention and subtle isolation issues
- Advisory locks: non-portable
- Blocking locks: they serialize workers
- Fallbacks of any kind: forbidden

## Related ADRs

- ADR-005
- ADR-012
- ADR-003
