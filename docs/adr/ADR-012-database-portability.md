# ADR-012: Database portability through dialect adapters and a shared behavioral contract

| Field | Value |
|---|---|
| Number | ADR-012 |
| Title | Database portability through dialect adapters and a shared behavioral contract |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

PostgreSQL and MySQL differ in RETURNING, upsert syntax, partial indexes, time functions, isolation defaults, UUID types, JSON behavior and the affected-rows semantics.

## Problem statement

How can LRM support both engines without lowest-common-denominator SQL or divergent behavior?

## Options considered

- A. Engine-specific adapters (dialect, claim strategy, capabilities) behind contracts, with one behavioral test suite run on both
- B. Eloquent and the query builder only
- C. PostgreSQL only

## Decision

Option A. No Eloquent inside the package. SQL lives only in `Infrastructure\Database`. Every behavioral test runs on both engines. SQLite and SQL Server are unsupported. MariaDB is refused for now (OD-03).

## Detailed technical reasoning

Correctness-critical operations (claiming, idempotent upserts, conditional updates, database time) need engine-specific SQL. Abstracting them through Eloquent hides locking semantics and makes behavior hard to verify. A shared behavioral suite is the only credible proof of 'identical behavior'.

## Advantages

- Optimal SQL per engine
- Verified equivalence

## Disadvantages

- Two SQL code paths to maintain
- CI cost (database matrix)

## Operational consequences

Operators choose either engine with equivalent guarantees.

## Security implications

Parameter binding is used everywhere. Identifiers come only from `TableNames`.

## Database implications

See postgresql-strategy and mysql-strategy. UUID storage is CHAR(36) ascii on MySQL.

## Alternatives rejected

- Eloquent-only
- Single engine

## Related ADRs

- ADR-004
- ADR-003
