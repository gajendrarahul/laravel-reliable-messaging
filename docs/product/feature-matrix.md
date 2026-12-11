# Feature Matrix

Legend: ✅ v1.0 · ⏳ candidate for v1.x (needs an ACR) · ❌ explicitly excluded

| Area | Feature | Status | Phase | Spec |
|---|---|---|---|---|
| Recording | Record in the host transaction (same connection) | ✅ | P2 | [ADR-001](../adr/ADR-001-transactional-outbox.md) |
| Recording | Reject recording outside a transaction | ✅ | P2 | [public-api](../api/public-api.md) |
| Recording | Idempotency key per tenant and producer | ✅ | P2 | [idempotency](../reliability/idempotency.md) |
| Recording | Correlation and causation propagation | ✅ | P2 | [logging](../observability/logging.md) |
| Recording | Schema version on messages | ✅ | P2 | [ADR-017](../adr/ADR-017-payload-versioning.md) |
| Recording | Auto-capture of Laravel events implementing an interface | ⏳ | n/a | n/a |
| Planning | Fan-out to subscribed endpoints in the same transaction | ✅ | P3 | [ADR-021](../adr/ADR-021-deterministic-delivery-planning.md) |
| Planning | Wildcard subscriptions (`order.*`, `*`) | ✅ | P3 | [message-lifecycle](../architecture/message-lifecycle.md) |
| Planning | Backfill to new endpoints | ⏳ | n/a | n/a |
| Dispatch | Claiming with SKIP LOCKED on PostgreSQL and MySQL | ✅ | P4 | [ADR-004](../adr/ADR-004-database-claiming.md) |
| Dispatch | Leases, begin-attempt, stale-worker protection | ✅ | P4 | [lease-management](../reliability/lease-management.md) |
| Dispatch | Graceful shutdown, release of unstarted items | ✅ | P4 | [concurrency-model](../architecture/concurrency-model.md) |
| Dispatch | Optional Redis wake-up | ✅ | P4 | [ADR-016](../adr/ADR-016-optional-redis.md) |
| Dispatch | Concurrent in-process HTTP (curl multi) | ⏳ | n/a | OD-09 |
| Dispatch | Ordered delivery | ❌ | n/a | [ADR-014](../adr/ADR-014-unordered-delivery.md) |
| Transport | HTTPS POST, JSON envelope | ✅ | P5 | [transport-contracts](../api/transport-contracts.md) |
| Transport | Kafka, SQS, SNS, RabbitMQ | ❌ (v1) | n/a | [ADR-020](../adr/ADR-020-http-only-v1.md) |
| Transport | mTLS client certificates, custom auth headers | ⏳ | n/a | n/a |
| Retry | Exponential backoff with full jitter | ✅ | P6 | [retry-policy](../reliability/retry-policy.md) |
| Retry | Retry-After honored | ✅ | P6 | same |
| Retry | Failure taxonomy (transient, permanent, security, configuration) | ✅ | P5/P6 | [failure-handling](../reliability/failure-handling.md) |
| DLQ | Inspect, filter, replay, discard, with audit | ✅ | P6 | [dead-letter-management](../reliability/dead-letter-management.md) |
| Circuit | Per-endpoint breaker, single probe | ✅ | P9 | [circuit-breaker](../reliability/circuit-breaker.md) |
| Security | HMAC-SHA256, key rotation with dual signatures | ✅ | P5/P7 | [hmac-signatures](../security/hmac-signatures.md) |
| Security | SSRF: IP classification, DNS pinning, no redirects | ✅ | P7 | [ssrf-protection](../security/ssrf-protection.md) |
| Security | Encrypted endpoint secrets | ✅ | P3/P7 | [secret-management](../security/secret-management.md) |
| Inbox | Verified ingest, then 202 | ✅ | P8 | [inbox-api](../api/inbox-api.md) |
| Inbox | Processing transactional with business writes | ✅ | P8 | [ADR-011](../adr/ADR-011-inbox-idempotency.md) |
| Inbox | Unverified sources (`verification: none`) | ❌ | n/a | [security-overview](../security/security-overview.md) |
| Tenancy | Shared database (`tenant_id`) | ✅ | P1 | [shared-database](../tenancy/shared-database.md) |
| Tenancy | Database per tenant | ✅ | P1 | [separate-database](../tenancy/separate-database.md) |
| Tenancy | Weighted fair claiming across tenants | ⏳ | n/a | OD-08 |
| Ops | `outbox:status`, `messaging:health` | ✅ | P9/P10 | [artisan-commands](../api/artisan-commands.md) |
| Ops | Prometheus metrics (via an adapter, no hard dependency) | ✅ | P10 | [metrics](../observability/metrics.md) |
| Ops | Dashboard UI | ❌ | n/a | n/a |
| DX | `Messaging::fake()`, `FakeTransport`, `InboxRequestFactory` | ✅ | P10 | [public-api](../api/public-api.md) |
| Databases | PostgreSQL 15–18, MySQL 8.4 and 9.x | ✅ | P1 | [compatibility-matrix](../release/compatibility-matrix.md) |
| Databases | MariaDB | ⏳ | n/a | OD-03 |
| Databases | SQLite, SQL Server | ❌ | n/a | [ADR-012](../adr/ADR-012-database-portability.md) |
