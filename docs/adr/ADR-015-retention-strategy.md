# ADR-015: Retention and pruning strategy

| Field | Value |
|---|---|
| Number | ADR-015 |
| Title | Retention and pruning strategy |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Outbox and inbox tables grow without bound. Attempt history and dead letters have audit value.

## Problem statement

What is retained, for how long, and how is it deleted safely?

## Options considered

- A. Operator-run, chunked pruning of terminal rows with configurable ages. Dead letters are never auto-pruned. The audit log is never pruned by LRM.
- B. Delete delivered rows immediately on success
- C. Table partitioning by time

## Decision

Option A. Defaults: delivered/completed messages 7 days, processed inbox 30 days, dead letters only with an explicit flag and age. Deletion order: attempts → deliveries → messages, in chunked transactions. FKs RESTRICT.

## Detailed technical reasoning

Immediate deletion destroys forensic data and producer idempotency windows. Partitioning is engine-specific and complicates unique keys (partition keys must be part of unique indexes on both engines), which would break the idempotency constraints. Chunked deletes keep lock times and replication lag bounded. Inbox retention doubles as the deduplication window, so its default must exceed common sender retry horizons.

## Advantages

- Predictable table size
- Preserved audit evidence

## Disadvantages

- Operators must schedule pruning
- The producer idempotency window equals retention

## Operational consequences

Schedule `outbox:prune` and `inbox:prune`. Monitor table sizes.

## Security implications

Retention limits how long payloads containing personal data are kept. Hosts may shorten it for data-protection obligations.

## Database implications

Prune indexes `(status, completed_at)` and `(status, processed_at)`. RESTRICT FKs enforce the children-first order.

## Alternatives rejected

- Immediate deletion
- Partitioning in v1

## Related ADRs

- ADR-011
- ADR-003
