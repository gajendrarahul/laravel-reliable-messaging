# ADR-008: Exponential backoff with full jitter and Retry-After

| Field | Value |
|---|---|
| Number | ADR-008 |
| Title | Exponential backoff with full jitter and Retry-After |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Transient failures are common. Synchronized retries after an outage can overload a recovering endpoint again.

## Problem statement

How should retry delays be computed and bounded?

## Options considered

- A. Exponential backoff with full jitter, capped, honoring Retry-After
- B. Exponential without jitter
- C. Equal or decorrelated jitter
- D. A fixed interval

## Decision

Option A with the defaults initial 5 s, multiplier 2, max 3600 s, 12 attempts. Retry-After raises the delay (it never lowers it), capped at 3600 s. A minimum delay of 1 s. Only the transient class is retried. The pipeline enforces exhaustion regardless of the policy implementation.

## Detailed technical reasoning

Full jitter (delay uniform in [0, cap]) spreads retries most evenly after correlated failures and is a widely used approach for avoiding retry storms. Decorrelated jitter has similar properties but is harder to bound and test. Honoring Retry-After respects receiver back-pressure. Capping it prevents a hostile or buggy receiver from parking deliveries indefinitely. Enforcing exhaustion in the pipeline means a host-supplied policy cannot cause unbounded retries.

## Advantages

- Storm avoidance
- A bounded retry horizon (about 2.4 h worst case)
- Deterministic tests with a seeded random source

## Disadvantages

- Individual retries can be very soon (near 0 s, floored at 1 s)
- Less predictable per-delivery timing

## Operational consequences

Receivers see retries spread over about 2.4 h. Inbox retention guidance depends on similar sender horizons.

## Security implications

Retry-After is capped so that it cannot be used to delay deliveries indefinitely.

## Database implications

Retries are new `available_at` values (one UPDATE). There is no in-memory sleeping.

## Alternatives rejected

- No jitter: storms
- Fixed interval: either too aggressive or too slow

## Related ADRs

- ADR-005
- ADR-009
- ADR-002
