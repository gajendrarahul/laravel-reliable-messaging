# ADR-019: Multi-tenancy through explicit tenant context, shared and separate databases

| Field | Value |
|---|---|
| Number | ADR-019 |
| Title | Multi-tenancy through explicit tenant context, shared and separate databases |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Hosts implement tenancy differently. Atomicity requires LRM tables next to the business data.

## Problem statement

How does LRM support both tenancy models without owning tenant management and without leaking context?

## Options considered

- A. Explicit `TenantContext` passed to every repository; host-implemented resolvers and manager; tables in the shared DB or in every tenant DB
- B. Global tenant state (static or container singleton)
- C. A central outbox database for all tenants

## Decision

Option A with modes single, shared and separate. `tenant_id` is on every row in all modes. Workers derive the context from rows (shared mode) or from tenant iteration (separate mode). Hybrid central-outbox layouts are rejected.

## Detailed technical reasoning

Global state leaks across jobs and Octane requests. Explicit parameters make leaks structurally impossible inside LRM. A central outbox cannot be atomic with tenant databases (two transactions), which contradicts ADR-001. Keeping `tenant_id` even in separate mode gives defense in depth and uniform keys.

## Advantages

- Works with any tenancy implementation
- Strong isolation guarantees, testable

## Disadvantages

- Hosts must implement resolvers
- Separate mode costs connection switching

## Operational consequences

Tenant migrations must include LRM. Workers may be sharded across tenant pools.

## Security implications

Tenant comes from routing data for inbound requests. Identity checks on connections. Cross-tenant signing is impossible.

## Database implications

Tenant-leading unique keys. All 8 tables live in each tenant database in separate mode.

## Alternatives rejected

- Global state
- Central outbox

## Related ADRs

- ADR-001
- ADR-011
