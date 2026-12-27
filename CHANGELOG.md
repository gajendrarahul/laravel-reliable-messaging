# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html) as described in [docs/release/versioning-policy.md](docs/release/versioning-policy.md).

## [Unreleased]

## [1.0.0] - 2026-12-27

The first stable release. The code is the same as in 1.0.0-rc.1.

## [1.0.0-rc.1] - 2026-12-27

The first release candidate.

### Added

- Phase 0 foundation: Composer package `gajendrarahul/laravel-reliable-messaging` (namespace `Gajendrarahul\ReliableMessaging\`).
- Service provider skeleton that merges and publishes `config/reliable-messaging.php` (tag `reliable-messaging-config`).
- Tooling: PHPUnit suites, Orchestra Testbench, PHPStan level 9 with Larastan, Pint, deptrac layer rules.
- Custom PHPStan rules: engine-specific SQL only in `Infrastructure\Database`, `TenantContext` first on tenant-aware repositories, no operator comparison of signatures.
- `docker-compose.test.yml` with PostgreSQL 15 and 18 and MySQL 8.4 and 9.
- GitHub Actions CI with a pull-request matrix and a nightly full matrix.
- Phase 1: migrations for the eight tables on PostgreSQL and MySQL (publish tag `reliable-messaging-migrations`), plus an optional tenant claim index.
- Database capability checks that refuse unsafe servers, SQL dialects, and a transaction runner that publishes events only after commit.
- Single, shared-database and separate-database tenancy with guaranteed tenant deactivation and a connection identity check.
- Dependency `ramsey/uuid` for UUIDv7 identifiers.
- Phase 2: `Messaging::record()` stores a message in the caller's database transaction, with the `OutboxableEvent` contract, idempotency keys, correlation and causation ids, payload limits, and the `MessageRecorded` event after commit.
- `Messaging::transaction()`, `Messaging::withContext()` and `Messaging::context()`.
- Phase 3: `Messaging::endpoints()` creates, updates, enables, disables, archives and lists webhook endpoints, and rotates their signing secrets. Secrets are encrypted at rest and shown once. Every change is written to the audit log.
- `record()` creates one delivery for each endpoint subscribed to the event type. Archiving an endpoint cancels its pending deliveries. The `EndpointChanged` and `DeliveryCancelled` events fire after commit.
- Phase 4: the `outbox:work` and `outbox:recover-expired` commands. Any number of workers can claim deliveries at once on PostgreSQL and MySQL; a delivery whose worker dies is recovered when its lease expires; SIGTERM finishes the current delivery and releases the rest. Optional Redis wake-up. Events `DeliveryLeaseExpired`, `StaleLeaseResultDiscarded`, `WorkerStarted`, `WorkerStopping` and `TenantSkipped`.
- A `redis` service in `docker-compose.test.yml`.
- Phase 5: deliveries are sent over HTTPS as webhooks signed with the endpoint's current secret (Standard Webhooks `v1`). Redirects are never followed, certificates are always checked, the connection goes only to the addresses that were checked, and responses are capped. Every failure is classified as transient, permanent, security or configuration. The `DeliverySucceeded` and `DeliveryAttemptFailed` events fire after commit.
- A `toxiproxy` service in `docker-compose.test.yml`.
- Phase 6: retries back off exponentially with full jitter and honor `Retry-After`. `retry.status_overrides` can reclassify HTTP statuses.
- `Messaging::deadLetters()` lists dead letters with their attempt history, and replays or discards them with an audit trail. Commands `outbox:retry-dead-letters`, `outbox:discard-dead-letters` and `outbox:prune`.
- Events `DeliveryRetryScheduled`, `DeliveryDeadLettered`, `DeliveryReplayed`, `MessageCompleted` and `MessageDeadLettered`.
- Phase 7: the full protection against requests to internal addresses (`SsrfGuard`, `IpRangePolicy`, `UrlPolicy`): every address of a host is checked, IPv4 addresses inside IPv6 ones are unwrapped, the connection is pinned to the checked addresses, and `security.allowed_cidrs` and `security.extra_blocked_cidrs` apply (the cloud metadata addresses can never be allowed). Endpoint URLs are checked when they are saved.
- During a secret rotation's overlap every delivery carries two signatures, and the attempt records the secret version.
- `StandardWebhooksVerifier`, the `InboundSignatureVerifier` and `InboundSecretProvider` contracts, and `InboundSecret`, for the inbox of a later phase.
- The redactor also removes credentials written as `token=...`, `password: ...` or in a URL's user info, and the key bytes of a secret.
- Phase 8: the inbox. A route receives signed webhooks (`POST /{prefix}[/{tenant}]/{source}`), verifies them, stores each one once by idempotency key and answers 202 only after the commit. `inbox:work` runs your `InboxProcessor` classes inside one transaction with the "processed" mark, so a crash leaves nothing half done. Failed messages retry, then dead-letter; `inbox:retry-dead-letters`, `inbox:discard-dead-letters`, `inbox:prune` and `outbox:recover-expired --target=inbox` manage them. `InboxRequestFactory` signs requests in tests. Events: `InboxMessageReceived`, `InboxDuplicateReceived`, `InboxRequestRejected`, `InboxMessageProcessed`, `InboxMessageSkipped`, `InboxProcessingFailed`, `InboxMessageDeadLettered`, `InboxMessageReplayed`.
- Phase 9: each endpoint has a circuit breaker. After five failures in a row (network errors, timeouts, 5xx, 408, 425, 429) the circuit opens and deliveries to that endpoint wait without using an attempt. After a cooldown (60 s, doubling to 900 s) one delivery goes through as a probe, and a success, or a permanent 4xx, closes the circuit. A healthy endpoint causes no writes to the breaker table. Events `CircuitOpened`, `CircuitHalfOpened`, `CircuitClosed` and `DeliveryDeferred`. The command `outbox:status` shows the backlog, dead letters, circuits and deferrals.
- Phase 10: observability. A `MetricsRecorder` contract with a fixed catalog of metrics and labels (`observability.metrics_recorder`; a null recorder by default, and a log recorder). Every event is counted, backlog and circuit gauges are set by the workers or by `outbox:status --metrics`, and a recorder that throws never breaks a delivery.
- Structured logs: every `messaging.*` line has the standard context keys, and secrets, payloads and headers are removed from log context. `observability.log_level=info` makes successful deliveries visible.
- `messaging:health`: read-only checks for a database, the schema, clock skew, backlog age, expired leases, dead letters, deferrals, open circuits, secrets and Redis, with exit codes 0, 1, 2 and 3 and a JSON report. Measured at 16 to 18 ms with a million finished rows.
- `messaging.correlation` middleware: one correlation id per request, taken from `X-Correlation-Id` only when `observability.trust_incoming_correlation` is on.
- Test helpers: `Messaging::fake()` with `assertRecorded`, `assertNotRecorded`, `assertRecordedTimes` and `assertNothingRecorded`, `Testing\InboxRequestFactory`, `Testing\FrozenClock` and `Testing\FakeTransport`; see docs/testing/test-utilities.md.
- `DeliveryDeadLettered::failureClass`, `InboxMessageDeadLettered::failureClass` and `InboxMessageProcessed::source` (nullable, last).
- `observability.events.delivery_succeeded=false` stops `DeliverySucceeded` from being dispatched.
- Guzzle 8 support, next to Guzzle 7. New Laravel 13 applications come with Guzzle 8.
- The lowest Guzzle versions are 7.19.1 and 8.8.1, which have no known security advisory. An application locked to an older one installs the package with `composer require ... -W`.
- User guides in `docs/guides/`, whose code samples are run by the `Documentation` test suite.
- `delivery.max_deferral_seconds` (default 7 days): a delivery that an open circuit or a disabled endpoint has held back for that long, with no attempt in between, is dead-lettered with `deferral_expired`. It adds the column `outbox_deliveries.deferred_since`. If you installed a development version from GitHub, add the column (`timestamptz(6) NULL`, on MySQL `DATETIME(6) NULL`) and the configuration key by hand: the original migration was changed because nothing has been released yet.
- `guzzlehttp/psr7` and `psr/http-message` are listed as dependencies. Guzzle already installs both.

### Fixed

- A worker no longer stops when the database cancels its claim because of a deadlock. It claims again, up to five times.
- An event listener that left a database transaction open on the package's connection made the outbox worker send webhooks without recording them, so they were sent again. The transaction is now rolled back and logged as `messaging.transaction_leak`.

### Security

- The SSRF guard also blocks Teredo, ISATAP forms of internal addresses, local-use NAT64 (`64:ff9b:1::/48`), other reserved ranges, and Azure's platform address. Cloud platform addresses stay blocked inside a range in `security.allowed_cidrs`. A network that uses local-use NAT64 must list its own prefix there.
- An inbox source with the `standard_webhooks_v1` verifier and the `header` idempotency strategy must use `webhook-id`. The application does not start with another header, because it is not signed and a captured request could be replayed under a new key.
- With several tenants, an inbox source may no longer take its secrets from the configuration, where they are the same for every tenant: a request signed for one tenant could be replayed to another. Bind an `InboundSecretProvider`, use a fixed tenant, or accept the risk with `secrets_shared_by_tenants`.

### Removed

- Laravel 11 support, before the first release: its security support has ended and Composer refuses to install it by default.
