# ADR-021: Deterministic delivery planning inside the recording transaction

| Field | Value |
|---|---|
| Number | ADR-021 |
| Title | Deterministic delivery planning inside the recording transaction |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Deliveries could be planned at recording time or later by a planner worker.

## Problem statement

When and how are the deliveries for a message determined?

## Options considered

- A. Plan inside the recording transaction from the tenant's non-archived endpoints, sorted by endpoint id, one delivery each
- B. Plan asynchronously in a worker after recording
- C. Resolve endpoints at send time (no delivery rows until then)

## Decision

Option A. The plan is a pure function of (tenant, event type, endpoint set visible to the transaction). Disabled endpoints are planned (and deferred at send time). Archived endpoints are excluded. `(message_id, endpoint_id)` is unique. Endpoints created later get no backfill.

## Detailed technical reasoning

Planning in the transaction makes the full set of obligations durable atomically with the fact (brief §4.1 step 3) and removes a whole class of planner-crash recovery. Asynchronous planning would need its own leasing and would let endpoint changes between commit and planning alter the outcome nondeterministically. Including disabled endpoints prevents data loss when an endpoint is paused. Sorting by id gives reproducible insert order (stable tests and lock ordering).

## Advantages

- Atomic obligations
- Reproducible
- No planner process

## Disadvantages

- A SELECT plus a multi-row INSERT inside every host transaction
- No backfill

## Operational consequences

Adding an endpoint affects only future messages. Operators needing backfill must re-record (a future feature).

## Security implications

Planning is tenant-scoped by query, with a planner assertion.

## Database implications

The planning index `(tenant_id, archived_at)`. Statement budget ≤ 3 per record.

## Alternatives rejected

- Asynchronous planning
- Send-time resolution

## Related ADRs

- ADR-001
- ADR-006
- ADR-019
