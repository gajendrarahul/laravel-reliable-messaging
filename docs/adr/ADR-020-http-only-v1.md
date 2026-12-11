# ADR-020: HTTP is the only transport in v1.0

| Field | Value |
|---|---|
| Number | ADR-020 |
| Title | HTTP is the only transport in v1.0 |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Brokers such as Kafka, SNS, SQS and RabbitMQ are common targets, but each brings dependencies and semantics of its own.

## Problem statement

Which transports ship in v1.0?

## Options considered

- A. HTTP only, behind the TransportDriver contract
- B. HTTP plus one broker
- C. Many transports

## Decision

Option A. Broker transports are future extensions (separate packages), each requiring its own ADR covering delivery semantics, failure classification and testing.

## Detailed technical reasoning

Each transport has different acknowledgement semantics, idempotency features and failure modes, and each would need its own test infrastructure. Shipping them would dilute the correctness effort on the core. The contract keeps the door open.

## Advantages

- Focused scope
- No heavy dependencies

## Disadvantages

- Broker users must bridge (for example HTTP to their own gateway)

## Operational consequences

None.

## Security implications

A smaller attack surface.

## Database implications

None.

## Alternatives rejected

- Multiple transports in v1

## Related ADRs

- ADR-013
