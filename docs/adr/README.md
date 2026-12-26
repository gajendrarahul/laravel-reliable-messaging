# Architecture Decision Records

## Process

- An ADR records one significant decision. It includes the context, the options considered, the consequences, and its security and database implications.
- **Status values:** `Proposed` (under discussion), `Accepted` (binding), `Superseded by ADR-NNN`, `Deprecated`.
- Accepted ADRs are immutable except for typo fixes and links. To change a decision, write a new ADR that supersedes the old one, filed together with an Architecture Change Request in [open-decisions](../architecture/open-decisions.md).
- Changing a frozen decision (F1–F11 in [architecture-overview](../architecture/architecture-overview.md#2-frozen-decisions)) also requires explicit user approval.
- File name: `ADR-NNN-short-slug.md`. Numbers are never reused.

## Index

| ADR | Title | Status |
|---|---|---|
| [001](ADR-001-transactional-outbox.md) | Transactional Outbox for outbound messaging | Accepted |
| [002](ADR-002-at-least-once-delivery.md) | At-least-once delivery semantics | Accepted |
| [003](ADR-003-database-durability.md) | The database as the sole durable authority | Accepted |
| [004](ADR-004-database-claiming.md) | Claiming with FOR UPDATE SKIP LOCKED and no unsafe fallback | Accepted |
| [005](ADR-005-lease-based-ownership.md) | Lease-based ownership with conditional writes | Accepted |
| [006](ADR-006-message-delivery-separation.md) | Separate message and delivery entities | Accepted |
| [007](ADR-007-destination-isolation.md) | Destination isolation | Accepted |
| [008](ADR-008-retry-backoff.md) | Exponential backoff with full jitter and Retry-After | Accepted |
| [009](ADR-009-circuit-breaker.md) | Per-endpoint database-backed circuit breaker | Accepted |
| [010](ADR-010-hmac-security.md) | HMAC-SHA256 signatures in the Standard Webhooks format | Accepted (interoperability is verified in P7) |
| [011](ADR-011-inbox-idempotency.md) | Transactional Inbox with durable deduplication | Accepted |
| [012](ADR-012-database-portability.md) | Database portability through dialect adapters | Accepted |
| [013](ADR-013-transport-drivers.md) | Pluggable transport driver contract | Accepted |
| [014](ADR-014-unordered-delivery.md) | Unordered delivery in v1.0 | Accepted |
| [015](ADR-015-retention-strategy.md) | Retention and pruning strategy | Accepted |
| [016](ADR-016-optional-redis.md) | Redis is optional and never authoritative | Accepted |
| [017](ADR-017-payload-versioning.md) | Payload storage and schema versioning | Accepted |
| [018](ADR-018-ssrf-protection.md) | SSRF protection through resolution-time validation and pinning | Accepted |
| [019](ADR-019-multi-tenancy.md) | Multi-tenancy through explicit tenant context | Accepted |
| [020](ADR-020-http-only-v1.md) | HTTP is the only transport in v1.0 | Accepted |
| [021](ADR-021-deterministic-delivery-planning.md) | Deterministic delivery planning inside the recording transaction | Accepted |
| [022](ADR-022-ramsey-uuid.md) | `ramsey/uuid` for UUIDv7 generation | Accepted |
| [023](ADR-023-psr7.md) | List `guzzlehttp/psr7` and `psr/http-message` | Accepted |

Every ADR is Accepted because each one implements a frozen decision from the brief or a mechanism those decisions require. Questions that genuinely need further investigation are tracked as open decisions (OD-01 … OD-09) and ACR-001, not as Proposed ADRs. OD-04 (deferral age limit) will become an amendment to ADR-009 if it is approved.
