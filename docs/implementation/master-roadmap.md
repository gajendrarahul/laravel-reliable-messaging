# Master Roadmap

| Phase | Name | Primary output | Depends on | Can run in parallel with |
|---|---|---|---|---|
| P0 | Architecture and Repository Foundation | Composer package skeleton, CI matrix, quality gates, Docker test databases | none | none |
| P1 | Database and Tenancy Foundation | Migrations (8 tables), dialects, capability checks, tenancy contracts and defaults, test harness | P0 | none |
| P2 | Transactional Outbox Core | `record()`, serializer, idempotency, context, after-commit events and wake-up | P1 | P7a (inbound verifier, pure) |
| P3 | Delivery Planning and Persistence | Endpoint manager, encrypted secrets, subscription matching, planning in the recording transaction | P2 | P7a |
| P4 | Distributed Dispatcher and Concurrency | Claim strategies, leases, begin-attempt, recovery, settle, `outbox:work`, `outbox:recover-expired` | P3 | P7a |
| P5 | HTTP Transport and Delivery Pipeline | Pipeline stages, Guzzle transport with pinning hook, envelope, basic signing, classification | P4 | P7a |
| P6 | Retry, Recovery and Dead-Letter Engine | Jitter policy, Retry-After, DLQ manager, replay, discard, prune, audit | P5 | P7b, P9 (after P5) |
| P7 | Security Architecture | P7a: verifier, redactor, IP policy (pure). P7b: SSRF guard integration, rotation, canary tests, TLS tests | P7a: P1 · P7b: P5 | see left |
| P8 | Inbox Processing Engine | Route and controller, sources, ingest, processing transaction, inbox worker and commands | P4, P6, P7 | P9 |
| P9 | Circuit Breaker and Operational Reliability | Breaker, deferrals, `outbox:status` | P5, P6 | P8 |
| P10 | Observability and Developer Experience | Events catalog completion, metrics, logs, health, fakes, Octane safety | P6, P8, P9 | none |
| P11 | Testing, Performance and Production Hardening | Long concurrency, failure injection, chaos, benchmarks, mutation | P10 | none |
| P12 | Documentation and Public Release | README, guides, examples, release | P11 | none |

P7 is split into **P7a** (pure, no transport dependency: `StandardWebhooksVerifier`, `HmacSha256Signer` vectors, `IpRangePolicy`, `UrlPolicy`, `Redactor`) and **P7b** (integration: SSRF guard in the pipeline, DNS pinning tests, rotation, TLS, canary). P5 uses the P7a classes if they are available. Otherwise P5 implements the signer itself and P7a later only adds the vectors test.

## Implementation dependency roadmap

```mermaid
flowchart LR
    P0[P0 Foundation] --> P1[P1 Database & Tenancy]
    P1 --> P2[P2 Outbox Core]
    P2 --> P3[P3 Delivery Planning]
    P3 --> P4[P4 Dispatcher & Concurrency]
    P4 --> P5[P5 HTTP Transport & Pipeline]
    P5 --> P6[P6 Retry, Recovery & DLQ]
    P1 --> P7a[P7a Security primitives]
    P5 --> P7b[P7b Security integration]
    P7a --> P7b
    P6 --> P8[P8 Inbox Engine]
    P7b --> P8
    P4 --> P8
    P5 --> P9[P9 Circuit Breaker & Ops]
    P6 --> P9
    P6 --> P10[P10 Observability & DX]
    P8 --> P10
    P9 --> P10
    P10 --> P11[P11 Hardening & Performance]
    P11 --> P12[P12 Docs & Release]
```

## Critical path

P0 → P1 → P2 → P3 → P4 → P5 → P6 → P8 → P10 → P11 → P12, with P7b feeding into P8. P9 and P7a are off the critical path.

## Release blockers by phase

| Not releasable until | Reason |
|---|---|
| P7b complete | Before P7b, outbound HTTP has only the interim private-IP filter (P5) |
| P9 complete | The circuit breaker is a v1.0 requirement |
| P11 complete | Correctness claims are unverified until chaos and failure injection pass |

## Phase completion protocol

At the end of every phase the implementing agent must: run the full cumulative test suite on both engines; run PHPStan level 9, Pint and deptrac; update the docs it changed (and nothing it did not touch); record deviations in [consistency-review](../architecture/consistency-review.md) or [open-decisions](../architecture/open-decisions.md); write `docs/implementation/reports/phase-XX-report.md`; and **stop and wait for approval** ([agent-handoff](agent-handoff.md)).
