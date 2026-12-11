# Goals and Non-Goals

## Goals (v1.0)

| # | Goal | Measured by |
|---|---|---|
| G1 | Zero lost or phantom outbound messages caused by process or network failure | Failure-injection suite ([failure-injection](../testing/failure-injection.md)) passes on every certified database |
| G2 | Inbound webhooks acknowledged only after durable storage, and processed with effective-once database effects | P8 crash tests |
| G3 | Safe horizontal scaling of workers using only the database | Concurrency suite C1–C7 ([concurrency-model](../architecture/concurrency-model.md)) |
| G4 | Identical behavior on PostgreSQL and MySQL | The same behavioral test suite runs on both engines in CI |
| G5 | Both tenancy models, with no cross-tenant access | The isolation suite ([tenant-isolation](../tenancy/tenant-isolation.md)) |
| G6 | Secure defaults: HTTPS, HMAC, SSRF protection, encrypted secrets, redacted logs | The security suite ([security-testing](../testing/security-testing.md)) |
| G7 | Operability: every stuck, failed or dead item can be found and acted on | Runbook procedures each tested in P11 |
| G8 | A small, stable public API | The public API surface ([public-api](../api/public-api.md)) is frozen at 1.0 |
| G9 | Static quality: PHPStan level 9, Pint, deptrac layers clean | CI |

## Non-goals (v1.0)

| Non-goal | Why | Where it might go |
|---|---|---|
| Exactly-once network delivery | Impossible over HTTP without receiver cooperation | Never. Receivers deduplicate on `webhook-id`. |
| Ordered delivery (global or per aggregate) | Ordering costs throughput and makes failures block healthy work (ADR-014) | Possibly an opt-in per-aggregate ordering in v2 |
| Kafka, SNS, SQS, RabbitMQ transports | Scope (ADR-020) | Separate packages implementing `TransportDriver` |
| A general message broker, pub/sub fabric, or workflow and saga orchestration | Scope creep | Out of scope permanently |
| Admin dashboard UI | Scope. The API, commands and events are enough to build one. | A separate package |
| Tenant provisioning or management | The host owns tenancy (ADR-019) | Never |
| Backfill to endpoints created after a message was recorded | Breaks deterministic planning (ADR-021) | Possibly a v1.x operator command |
| Custom per-endpoint HTTP headers or auth schemes (OAuth, basic) | Security review needed for secret handling | v1.x candidate |
| SQLite, SQL Server, MariaDB | Locking semantics (ADR-004, OD-03) | MariaDB may come in v1.x |
| Payload transformation or templating per endpoint | Belongs in host code | Never |
| Redis as a durable store | ADR-016 | Never |
