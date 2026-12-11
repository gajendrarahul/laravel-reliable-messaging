# ADR-016: Redis is optional and never authoritative

| Field | Value |
|---|---|
| Number | ADR-016 |
| Title | Redis is optional and never authoritative |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Polling adds latency. Redis can provide low-latency wake-ups.

## Problem statement

What role may Redis play?

## Options considered

- A. Optional wake-up notifications (and shared metrics storage), never correctness state
- B. Redis-backed leases and queues
- C. No Redis support

## Decision

Option A. `RedisWakeupNotifier` pushes a tenant-keyed token after commit. Workers BLPOP with a timeout equal to their current poll sleep. Any Redis failure falls back to polling with a rate-limited warning. Health reports Redis problems as WARNING only.

## Detailed technical reasoning

Wake-ups are idempotent hints: a lost hint only costs latency up to the poll interval, and a spurious hint costs one empty claim. That makes Redis safe for this purpose and unsafe for anything else (ADR-003).

## Advantages

- Lower latency when available
- Zero correctness dependency

## Disadvantages

- Another optional component to configure

## Operational consequences

The system remains fully operational with Redis down. Latency rises to the polling bound.

## Security implications

Wake-up messages contain only tenant ids and no payloads.

## Database implications

Without Redis, polling claim queries run at the adaptive sleep rate (index-only when idle).

## Alternatives rejected

- Redis leases or queues
- No acceleration at all

## Related ADRs

- ADR-003
- ADR-009
