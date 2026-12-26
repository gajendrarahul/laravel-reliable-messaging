# ADR-009: Per-endpoint database-backed circuit breaker

| Field | Value |
|---|---|
| Number | ADR-009 |
| Title | Per-endpoint database-backed circuit breaker |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

An endpoint that is down will fail every delivery and consume attempts and worker time.

## Problem statement

How can LRM stop wasting attempts on a dead endpoint without losing messages, and recover safely?

## Options considered

- A. A breaker per endpoint in the database: closed, open, half_open; consecutive-failure threshold; a single probe through a conditional UPDATE; deferral without consuming attempts
- B. An in-memory breaker per worker
- C. A Redis-backed breaker
- D. No breaker (retry only)

## Decision

Option A with threshold 5, open 60 s doubling to 900 s, and a probe lease equal to the delivery lease. Only network and HTTP transient failures count. Permanent 4xx responses during a probe count as reachability.

## Detailed technical reasoning

In-memory breakers do not share state across workers, so N workers each keep hitting the endpoint. Redis would introduce a second authority (ADR-016). A single row per endpoint with conditional updates gives fleet-wide state and atomic probe election. Deferral uses the delivery's `available_at`, so deferred deliveries cost nothing while they wait. Healthy-path success writes are skipped (`consecutive_failures` is already 0), so the breaker row does not become a hot spot.

## Advantages

- Fleet-wide protection
- Exactly one probe
- No attempts burnt during outages

## Disadvantages

- Breaker writes inside T4 on failures
- Deferred deliveries can wait for a long time. Since 2026-12-26 they are dead-lettered after `delivery.max_deferral_seconds` (OD-04)

## Operational consequences

Open circuits are visible in status, health, events and metrics. Deferral age must be monitored.

## Security implications

Limits the load a failing endpoint can extract from the system.

## Database implications

One row per endpoint. The lock order places breakers after deliveries and attempts and before messages.

## Alternatives rejected

- Per-worker memory
- Redis
- No breaker

## Related ADRs

- ADR-007
- ADR-008
- ADR-016
