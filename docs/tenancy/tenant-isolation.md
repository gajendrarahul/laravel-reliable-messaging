# Tenant Isolation

## Isolation properties

| # | Property | Mechanism |
|---|---|---|
| I1 | A tenant's message is only ever planned to that tenant's endpoints | The planning query filters on `tenant_id`, plus the planner assertion |
| I2 | Child rows inherit the parent's tenant | Repositories copy `tenant_id` from the parent row. It is never taken from input. |
| I3 | Lookups by id cannot cross tenants | Every by-id query includes `tenant_id`. API methods taking ids also take `TenantContext`. |
| I4 | Idempotency is tenant-scoped | Unique keys start with `tenant_id` |
| I5 | Operator commands do not affect other tenants by accident | Bulk commands in `shared`/`separate` mode require `--tenant=` or an explicit `--all-tenants` |
| I6 | Worker context never leaks between items or tenants | `TenantScope` with `finally`, transaction hygiene check, connection identity check |
| I7 | Inbound requests cannot pick a tenant through the payload | The tenant comes from routing data only (ACR-002) |
| I8 | Secrets of one tenant can never sign another tenant's deliveries | The endpoint is loaded by `(id, tenant_id)` from the delivery's tenant. The signer receives only that endpoint's secrets. |
| I9 | Events, logs and metrics do not mix tenants | Events carry `tenantId`. Logs include `tenant_id`. Metrics have **no** tenant label by default (cardinality), so per-tenant views come from logs or `outbox:status --tenant`. |

## Required tests (P1, P3, P4, P8, P11)

| Test | Setup | Assertion |
|---|---|---|
| `CrossTenantPlanningTest` | Tenants A and B each have an endpoint subscribed to `*`. Record for A. | Exactly 1 delivery, to A's endpoint |
| `CrossTenantLookupTest` | Endpoint e belongs to B | `endpoints()->find(ctxA, e)` returns null. `deadLetters()->replay(ctxA, deliveryOfB)` affects 0 rows. |
| `TenantIdempotencyScopeTest` | Same key in A and B | Two messages are recorded. A duplicate within A returns the existing message. |
| `WorkerContextLeakTest` | Shared mode, alternating A/B deliveries, a processor or listener that records `activate` calls | The context sequence matches the rows. `deactivate` is called the same number of times as `activate`, including when exceptions are thrown. |
| `SeparateDbRoutingTest` | Two real tenant databases, dynamic `tenant` connection | Each delivery is completed in its own database. The connection identity check catches a deliberately mis-pointed connection. |
| `TransactionLeakTest` | A processor that begins a transaction and does not close it | The worker rolls it back, logs CRITICAL, and the next tenant's work is unaffected |
| `InboundTenantSpoofTest` | Body contains `"tenant_id":"B"` and the route says A | Stored under A, or rejected if A is unknown. Never stored under B. |
| `BulkCommandScopeTest` | `outbox:retry-dead-letters` without `--tenant` in shared mode | Exit code 2 with a message requiring `--tenant` or `--all-tenants` |
