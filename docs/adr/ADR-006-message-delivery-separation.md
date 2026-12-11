# ADR-006: Separate message and delivery entities

| Field | Value |
|---|---|
| Number | ADR-006 |
| Title | Separate message and delivery entities |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

One event may go to several endpoints, each with independent success, failure and retry behavior.

## Problem statement

Should the outbox row be the unit of delivery, or should deliveries be separate?

## Options considered

- A. `outbox_messages` (an immutable fact) plus `outbox_deliveries` (one per endpoint)
- B. One row per message with a JSON map of endpoint states
- C. Copy the message per endpoint

## Decision

Option A. All delivery state (status, attempts, schedule, lease, failure, dead letter) lives on the delivery. Message status is a derived summary maintained by the settle step.

## Detailed technical reasoning

Option B serializes all endpoint state on one row (contention, no indexing, no SKIP LOCKED per endpoint). Option C duplicates payloads and loses the identity of the fact (`webhook-id` must be the same fact id for every endpoint). Option A allows per-endpoint claiming, retries and dead-letters, while the shared message id preserves identity.

## Advantages

- Independent destinations
- Indexable per-delivery state
- Payload stored once

## Disadvantages

- Settle step contention on the message row for large fan-outs
- More rows

## Operational consequences

Operators inspect and replay deliveries, not messages.

## Security implications

None specific.

## Database implications

Unique `(message_id, endpoint_id)`. Settle locks the message row, following the global lock order.

## Alternatives rejected

- JSON state map
- Payload copies

## Related ADRs

- ADR-007
- ADR-021
