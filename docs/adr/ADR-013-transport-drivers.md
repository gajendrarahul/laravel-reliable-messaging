# ADR-013: Pluggable transport driver contract

| Field | Value |
|---|---|
| Number | ADR-013 |
| Title | Pluggable transport driver contract |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

v1.0 is HTTP-only (ADR-020), but future transports are anticipated.

## Problem statement

How should transport be abstracted without over-engineering v1?

## Options considered

- A. One `TransportDriver` contract returning a classified-neutral `TransportResult`. Classification lives in the pipeline.
- B. No abstraction (hard-coded Guzzle)
- C. A full middleware-chain pipeline that is user-configurable

## Decision

Option A with exactly one production driver (HTTP) and one fake. The pipeline stages are fixed, not user-configurable.

## Detailed technical reasoning

The contract isolates the external effect, which is needed for tests anyway (interface admission rule c). Keeping classification outside the driver means future drivers reuse the failure taxonomy. A configurable middleware chain would expand the public API and the room for misconfiguration (for example removing the SSRF stage).

## Advantages

- Testability
- A clear extension point

## Disadvantages

- The HTTP-specific fields of TransportRequest would need generalization for other transports

## Operational consequences

None in v1.

## Security implications

Fixed stages guarantee that SSRF checks and signing always run.

## Database implications

None.

## Alternatives rejected

- Hard-coding
- Configurable middleware

## Related ADRs

- ADR-020
- ADR-018
