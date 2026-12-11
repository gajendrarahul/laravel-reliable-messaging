# ADR-017: Payload storage and schema versioning

| Field | Value |
|---|---|
| Number | ADR-017 |
| Title | Payload storage and schema versioning |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Payload shapes evolve. Retries must send identical bytes. jsonb/JSON columns normalize content.

## Problem statement

How should payloads be stored, serialized and versioned?

## Options considered

- A. Canonical JSON text stored verbatim plus a `schema_version` integer chosen by the producer, with the envelope built deterministically
- B. jsonb/JSON columns
- C. Serialized PHP objects

## Decision

Option A. `payload` is text containing the serializer's output. `payload_hash` is SHA-256 of that text. The envelope splices it in as `data` without re-encoding. Producers bump `schemaVersion()` on breaking changes and may emit both versions as separate event types or versions during migration windows.

## Detailed technical reasoning

jsonb reorders keys and collapses duplicates, and MySQL JSON normalizes as well. Neither guarantees byte stability, and both make the stored hash meaningless. PHP serialization couples stored data to class definitions and is a security risk. Text storage keeps hashing, idempotency conflict detection and receiver-side body hashing reliable.

## Advantages

- Byte-stable retries
- Reliable hashing
- Language-neutral

## Disadvantages

- No JSON querying on payloads (not needed by LRM)

## Operational consequences

Receivers branch on `schema_version`. Producers document event schemas.

## Security implications

No object deserialization. The depth limit and size limit block abuse.

## Database implications

`text`/`MEDIUMTEXT` payload, `char(64)` hash.

## Alternatives rejected

- jsonb/JSON
- PHP serialize

## Related ADRs

- ADR-001
- ADR-010
