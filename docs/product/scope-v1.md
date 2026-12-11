# Scope: v1.0

This is the exact v1.0 boundary. Anything not listed under **In scope** is out of scope. Adding it requires an ACR in [open-decisions](../architecture/open-decisions.md).

## In scope

### Outbound
- `Messaging::record()` / `OutboxRecorder` with a mandatory transaction, idempotency keys, correlation and causation, a payload size limit and schema versions.
- Endpoint management API (`EndpointManager`): create, update, enable, disable, archive, rotate secret, find, list. Tenant-scoped.
- Subscription matching: exact, prefix `*`, global `*`.
- Deterministic delivery planning inside the recording transaction.
- Workers (`outbox:work`) with claiming on PostgreSQL and MySQL, leases, begin-attempt accounting, recovery, graceful shutdown, optional Redis wake-up.
- An HTTPS transport with HMAC-SHA256 (Standard Webhooks compatible), timeouts, response limits, no redirects, and SSRF protection with DNS pinning.
- Retry with exponential backoff, full jitter and Retry-After. A failure taxonomy.
- Dead letters: inspection (API and `outbox:status`), filtered replay, discard, audit log.
- A per-endpoint circuit breaker (closed, open, half-open) with a single probe and deferrals that consume no attempts.
- Pruning (`outbox:prune`).

### Inbound
- A route and controller (opt-in), source definitions in config, `standard_webhooks_v1` verification, a pluggable `InboundSignatureVerifier`, a replay window, size limits, tenant resolution from routing data.
- Durable ingest with deduplication, then 202.
- Workers (`inbox:work`) that call `InboxProcessor` inside a transaction with lease verification.
- Retry, dead letters, replay (`inbox:retry-dead-letters`), pruning (`inbox:prune`).

### Cross-cutting
- Tenancy modes `single`, `shared`, `separate`, and the contracts `TenantContextResolver`, `TenantConnectionResolver`, `TenantDatabaseManager`, `TenantAwareRepository`.
- Lifecycle events, structured logs, the metrics contract (no Prometheus dependency), `messaging:health`, `outbox:status`.
- Testing utilities: `Messaging::fake()`, `FakeTransport`, `InboxRequestFactory`.
- PostgreSQL 15–18 and MySQL 8.4 / 9.x certified. PHP 8.3–8.5. Laravel 12, 13.

## Out of scope (v1.0)

Every non-goal in [goals-and-non-goals](goals-and-non-goals.md), plus: a UI, multi-region active-active coordination, payload encryption at rest (beyond the database's own encryption), per-endpoint rate limiting (beyond the circuit breaker and Retry-After), batching of multiple messages into one HTTP request, and outbound mTLS client certificates.

## Additional commands beyond the brief's list

`inbox:prune`, `outbox:discard-dead-letters` and `inbox:discard-dead-letters` exist because pruning and discarding inbox and outbox records are distinct, audited operations that should not be overloaded onto the retry commands. They are specified in [artisan-commands](../api/artisan-commands.md).
