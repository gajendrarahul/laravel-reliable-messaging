# ADR-007: Destination isolation

| Field | Value |
|---|---|
| Number | ADR-007 |
| Title | Destination isolation |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

A failing or slow endpoint must not delay or affect deliveries to other endpoints or tenants.

## Problem statement

How does LRM keep failures at one destination from affecting others?

## Options considered

- A. Per-delivery scheduling plus a per-endpoint circuit breaker plus per-endpoint timeouts
- B. Per-endpoint queues and dedicated workers
- C. Global backoff

## Decision

Option A. Each delivery has its own `available_at`. Failures reschedule only that delivery. An open circuit defers only that endpoint's deliveries, without consuming attempts. Timeouts are bounded per endpoint.

## Detailed technical reasoning

With unordered delivery (ADR-014), nothing has to wait behind a failing destination. Deferral by `available_at` takes a dead endpoint's deliveries out of the eligible set, so workers spend their time on healthy endpoints. Dedicated per-endpoint workers do not scale to thousands of endpoints.

## Advantages

- Healthy endpoints are unaffected
- No per-endpoint infrastructure

## Disadvantages

- Slow (not failing) endpoints still occupy workers up to their timeout

## Operational consequences

Operators can lower an endpoint's timeout and watch for open circuits.

## Security implications

It limits the impact of a malicious slow endpoint (slowloris) to its own timeout budget.

## Database implications

None beyond the claim index on `available_at`.

## Alternatives rejected

- Per-endpoint workers
- Global backoff

## Related ADRs

- ADR-006
- ADR-009
- ADR-014
