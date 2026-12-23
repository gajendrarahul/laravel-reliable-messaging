# Laravel Reliable Messaging: Documentation Index

These documents are the **single source of truth** for the design and implementation of Laravel Reliable Messaging (LRM). LRM is a standalone Laravel package that provides a Transactional Outbox with reliable HTTP webhook delivery, and a Transactional Inbox for reliable webhook ingestion, on PostgreSQL and MySQL.

> Delivery guarantee: **at-least-once, unordered**. LRM never promises exactly-once network delivery. See [delivery-guarantees](architecture/delivery-guarantees.md).

Using the package rather than building it? Start with [getting started](guides/getting-started.md): the [guides](guides/) are the user documentation.

## How to read this documentation

| If you are… | Read in this order |
|---|---|
| New to the project | product/product-overview → architecture/architecture-overview → architecture/system-architecture → architecture/message-lifecycle |
| Implementing a phase | implementation/agent-handoff → implementation/master-roadmap → your phase file → the documents the phase file lists |
| Reviewing a database change | database/schema-specification → database/indexes-and-constraints → database/postgresql-strategy / mysql-strategy |
| Reviewing security | security/security-overview → security/threat-model → the remaining security documents |
| Operating LRM in production | release/operational-runbook → api/artisan-commands → observability/health-checks |

## Precedence when documents disagree

1. [architecture/architecture-overview.md](architecture/architecture-overview.md): frozen decisions, terminology and canonical status names.
2. [database/schema-specification.md](database/schema-specification.md): authoritative column-level schema.
3. [architecture/message-lifecycle.md](architecture/message-lifecycle.md): authoritative state machines.
4. ADRs with status *Accepted*.
5. Everything else.

If you find a contradiction, record it in [architecture/consistency-review.md](architecture/consistency-review.md) and resolve it **before** implementing. Do not resolve it silently in code.

## Document map

### Product
- [product-overview](product/product-overview.md): the problem LRM solves, who it is for, and its value.
- [goals-and-non-goals](product/goals-and-non-goals.md)
- [scope-v1](product/scope-v1.md): exact v1.0 boundary.
- [feature-matrix](product/feature-matrix.md)
- [success-criteria](product/success-criteria.md)

### Architecture
- [architecture-overview](architecture/architecture-overview.md): **authoritative baseline** (frozen decisions, glossary, naming).
- [system-architecture](architecture/system-architecture.md): runtime topology and the complete system diagram.
- [component-design](architecture/component-design.md): the 21 modules.
- [dependency-rules](architecture/dependency-rules.md): layering and enforced dependency direction.
- [sequence-diagrams](architecture/sequence-diagrams.md)
- [message-lifecycle](architecture/message-lifecycle.md): all state machines.
- [concurrency-model](architecture/concurrency-model.md)
- [delivery-guarantees](architecture/delivery-guarantees.md)
- [recovery-architecture](architecture/recovery-architecture.md)
- [technology-decisions](architecture/technology-decisions.md): verified compatibility facts versus proposals.
- [open-decisions](architecture/open-decisions.md): open-decision register and change requests.
- [consistency-review](architecture/consistency-review.md)

### Database
[database-overview](database/database-overview.md) · [schema-specification](database/schema-specification.md) · [data-dictionary](database/data-dictionary.md) · [entity-relationship](database/entity-relationship.md) · [indexes-and-constraints](database/indexes-and-constraints.md) · [postgresql-strategy](database/postgresql-strategy.md) · [mysql-strategy](database/mysql-strategy.md) · [migration-strategy](database/migration-strategy.md)

### Tenancy
[tenancy-overview](tenancy/tenancy-overview.md) · [shared-database](tenancy/shared-database.md) · [separate-database](tenancy/separate-database.md) · [tenant-context](tenancy/tenant-context.md) · [connection-management](tenancy/connection-management.md) · [tenant-isolation](tenancy/tenant-isolation.md)

### API
[public-api](api/public-api.md) · [contracts](api/contracts.md) · [facade-design](api/facade-design.md) · [event-contracts](api/event-contracts.md) · [transport-contracts](api/transport-contracts.md) · [inbox-api](api/inbox-api.md) · [artisan-commands](api/artisan-commands.md)

### Reliability
[retry-policy](reliability/retry-policy.md) · [dead-letter-management](reliability/dead-letter-management.md) · [circuit-breaker](reliability/circuit-breaker.md) · [lease-management](reliability/lease-management.md) · [idempotency](reliability/idempotency.md) · [failure-handling](reliability/failure-handling.md)

### Security
[security-overview](security/security-overview.md) · [threat-model](security/threat-model.md) · [hmac-signatures](security/hmac-signatures.md) · [replay-protection](security/replay-protection.md) · [ssrf-protection](security/ssrf-protection.md) · [secret-management](security/secret-management.md) · [secure-logging](security/secure-logging.md)

### Observability
[logging](observability/logging.md) · [metrics](observability/metrics.md) · [lifecycle-events](observability/lifecycle-events.md) · [health-checks](observability/health-checks.md)

### Testing
[testing-strategy](testing/testing-strategy.md) · [unit-testing](testing/unit-testing.md) · [integration-testing](testing/integration-testing.md) · [concurrency-testing](testing/concurrency-testing.md) · [security-testing](testing/security-testing.md) · [failure-injection](testing/failure-injection.md) · [performance-testing](testing/performance-testing.md) · [test-utilities](testing/test-utilities.md) · [mutation-baseline](testing/mutation-baseline.md)

### Implementation
[master-roadmap](implementation/master-roadmap.md) · [agent-handoff](implementation/agent-handoff.md) · phases [P0](implementation/phase-00-foundation.md) · [P1](implementation/phase-01-database-tenancy.md) · [P2](implementation/phase-02-outbox-core.md) · [P3](implementation/phase-03-delivery-planning.md) · [P4](implementation/phase-04-dispatcher.md) · [P5](implementation/phase-05-http-transport.md) · [P6](implementation/phase-06-retry-dlq.md) · [P7](implementation/phase-07-security.md) · [P8](implementation/phase-08-inbox.md) · [P9](implementation/phase-09-circuit-breaker.md) · [P10](implementation/phase-10-observability.md) · [P11](implementation/phase-11-production-hardening.md) · [P12](implementation/phase-12-release.md)

### ADRs
[ADR index](adr/README.md): ADR-001 to ADR-022.

### Release
[compatibility-matrix](release/compatibility-matrix.md) · [release-checklist](release/release-checklist.md) · [versioning-policy](release/versioning-policy.md) · [operational-runbook](release/operational-runbook.md) · [runbook-evidence](release/runbook-evidence.md)

## Mandatory diagram index

| # | Diagram | Location |
|---|---|---|
| 1 | Complete system architecture | [system-architecture](architecture/system-architecture.md#complete-system-architecture) |
| 2 | Transactional Outbox sequence | [sequence-diagrams](architecture/sequence-diagrams.md#1-transactional-outbox-recording) |
| 3 | Transaction rollback sequence | [sequence-diagrams](architecture/sequence-diagrams.md#2-transaction-rollback) |
| 4 | Message fan-out | [sequence-diagrams](architecture/sequence-diagrams.md#3-message-fan-out) |
| 5 | Distributed worker claiming | [concurrency-model](architecture/concurrency-model.md#distributed-claiming) |
| 6 | Lease expiration and recovery | [lease-management](reliability/lease-management.md#lease-expiration-and-recovery) |
| 7 | HTTP delivery pipeline | [sequence-diagrams](architecture/sequence-diagrams.md#4-http-delivery-pipeline) |
| 8 | Retry lifecycle | [retry-policy](reliability/retry-policy.md#retry-lifecycle) |
| 9 | Dead-letter replay | [dead-letter-management](reliability/dead-letter-management.md#replay-sequence) |
| 10 | Circuit-breaker lifecycle | [circuit-breaker](reliability/circuit-breaker.md#state-machine) |
| 11 | Incoming webhook lifecycle | [inbox-api](api/inbox-api.md#incoming-webhook-lifecycle) |
| 12 | Inbox idempotency | [idempotency](reliability/idempotency.md#inbox-idempotency) |
| 13 | Shared database tenancy | [shared-database](tenancy/shared-database.md#topology) |
| 14 | Separate database tenancy | [separate-database](tenancy/separate-database.md#topology) |
| 15 | Tenant-aware worker lifecycle | [tenant-context](tenancy/tenant-context.md#tenant-aware-worker-lifecycle) |
| 16 | Component dependency | [dependency-rules](architecture/dependency-rules.md#component-dependency-diagram) |
| 17 | Implementation dependency roadmap | [master-roadmap](implementation/master-roadmap.md#implementation-dependency-roadmap) |
