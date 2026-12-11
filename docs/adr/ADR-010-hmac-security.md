# ADR-010: HMAC-SHA256 signatures in the Standard Webhooks format

| Field | Value |
|---|---|
| Number | ADR-010 |
| Title | HMAC-SHA256 signatures in the Standard Webhooks format |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Receivers must authenticate LRM deliveries and detect tampering. Senders to LRM's inbox must be authenticated.

## Problem statement

Which signature scheme should LRM use for both directions?

## Options considered

- A. HMAC-SHA256 over `id.timestamp.body` in the Standard Webhooks header format
- B. A custom HMAC header format
- C. Asymmetric signatures (Ed25519)
- D. mTLS

## Decision

Option A for v1.0 in both directions, with key rotation through dual signatures during an overlap window. Pluggable verifiers support other inbound schemes. Compatibility must be validated against the specification's test vectors in P7.

## Detailed technical reasoning

HMAC-SHA256 is fast and universally available, and it is the de facto standard for webhooks. Signing the id and timestamp together with the body prevents id swapping and replay outside the tolerance window. Adopting an existing open format gives receivers ready-made libraries. Asymmetric signatures avoid shared secrets but complicate key distribution. They are a possible future scheme behind the same signer contract.

## Advantages

- Interoperable
- Cheap
- Supports rotation

## Disadvantages

- Shared secrets must be protected on both sides

## Operational consequences

Secret rotation procedures (overlap of 24 h by default). Receivers must verify the raw body bytes.

## Security implications

Constant-time comparison, timestamp tolerance, no unsigned mode, and secrets encrypted at rest.

## Database implications

`secret_encrypted`, `previous_secret_encrypted`, `secret_version` columns.

## Alternatives rejected

- A custom format: no ecosystem
- mTLS-only: operationally heavy for SaaS customers

## Related ADRs

- ADR-018
- ADR-011
