# ADR-002: At-least-once delivery semantics

| Field | Value |
|---|---|
| Number | ADR-002 |
| Title | At-least-once delivery semantics |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Delivery happens over HTTP to systems outside LRM's transaction boundary. A response can be lost after the receiver committed its work.

## Problem statement

What delivery guarantee should LRM promise, and how is it communicated?

## Options considered

- A. At-least-once with stable message ids for receiver deduplication
- B. At-most-once (no retry after an ambiguous failure)
- C. Claimed exactly-once

## Decision

Option A. Every planned delivery is retried until it succeeds or dead-letters. `webhook-id` is stable across attempts and replays. The documentation lists every duplicate source and requires receivers to deduplicate.

## Detailed technical reasoning

Exactly-once delivery across a network boundary requires the receiver to take part in the protocol (the two-generals problem). It cannot be provided by the sender. At-most-once loses messages whenever a timeout is ambiguous, which violates the core goal. At-least-once together with idempotent receivers gives effectively-once processing, and LRM's own inbox implements the receiver side.

## Advantages

- No message loss
- An honest, testable guarantee

## Disadvantages

- Receivers must implement deduplication
- Duplicates occur after crashes and timeouts

## Operational consequences

Duplicate rates rise during incidents (timeouts, worker crashes). Metrics on abandoned attempts help explain receiver-side duplicates.

## Security implications

Replays of the same id are legitimate. Receivers must deduplicate by id rather than reject on duplicate timestamps.

## Database implications

Attempts are counted before I/O so that retries are bounded even across crashes.

## Alternatives rejected

- At-most-once: unacceptable loss
- An exactly-once claim: false advertising

## Related ADRs

- ADR-001
- ADR-005
- ADR-011
- ADR-014
