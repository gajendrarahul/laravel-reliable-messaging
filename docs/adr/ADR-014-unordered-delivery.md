# ADR-014: Unordered delivery in v1.0

| Field | Value |
|---|---|
| Number | ADR-014 |
| Title | Unordered delivery in v1.0 |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Ordering guarantees require serializing deliveries per key and blocking subsequent ones on failure.

## Problem statement

Should LRM guarantee any delivery order?

## Options considered

- A. No ordering guarantee
- B. Per-aggregate FIFO
- C. Global FIFO

## Decision

Option A. Deliveries are independent. Concurrent workers can deliver them in any order, and retries reorder further.

## Detailed technical reasoning

Per-aggregate ordering requires head-of-line blocking (one failing delivery blocks all later ones for that aggregate), per-key locking in claims, and complicates SKIP LOCKED claiming and DLQ semantics (what happens to the successors of a dead letter?). Many webhook consumers fetch current state or use version fields, so ordering adds cost for limited benefit. Envelopes carry `occurred_at` and the aggregate identity to help receivers order if they need to.

## Advantages

- Maximum throughput and isolation
- Simple claiming

## Disadvantages

- Receivers that need order must handle it themselves

## Operational consequences

Documentation must state it prominently.

## Security implications

None.

## Database implications

The claim orders by `available_at` for approximate fairness only.

## Alternatives rejected

- Per-aggregate FIFO (possible v2 opt-in)
- Global FIFO

## Related ADRs

- ADR-002
- ADR-007
