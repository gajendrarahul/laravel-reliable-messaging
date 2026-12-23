# Tenant Isolation

## Isolation properties

| # | Property | Mechanism |
|---|---|---|
| I1 | A tenant's message is only ever planned to that tenant's endpoints | The planning query filters on `tenant_id`, plus the planner assertion |
| I2 | Child rows inherit the parent's tenant | Repositories copy `tenant_id` from the parent row. It is never taken from input. |
| I3 | Lookups by id cannot cross tenants | Every by-id query includes `tenant_id`. API methods taking ids also take `TenantContext`. |
| I4 | Idempotency is tenant-scoped | Unique keys start with `tenant_id` |
| I5 | Operator commands do not affect other tenants by accident | Bulk commands in `shared`/`separate` mode require `--tenant=` or an explicit `--all-tenants` |
| I6 | Worker context never leaks between items or tenants | `TenantScope` with `finally`, a check for transactions left open by processors, listeners and other host code (`TransactionGuard`), connection identity check |
| I7 | Inbound requests cannot pick a tenant through the payload | The tenant comes from routing data only (ACR-002) |
| I8 | Secrets of one tenant can never sign another tenant's deliveries | The endpoint is loaded by `(id, tenant_id)` from the delivery's tenant. The signer receives only that endpoint's secrets. |
| I9 | Events, logs and metrics do not mix tenants | Events carry `tenantId`. Logs include `tenant_id`. Metrics have **no** tenant label by default (cardinality), so per-tenant views come from logs or `outbox:status --tenant`. |

## Tests

| Test | Setup | Assertion |
|---|---|---|
| `CrossTenantPlanningTest` | Tenants A and B each have an endpoint subscribed to `*`. Record for A. | Exactly 1 delivery, to A's endpoint |
| `EndpointRepositoryTest`, `MessageRepositoryTest`, `DeadLetterListPaginationTest` | An endpoint, a message and a dead letter belong to one tenant; another asks for them | It finds nothing, and its updates to the endpoint change nothing |
| `MessageRepositoryTest`, `InboundTenantSpoofTest` | Same key in A and B, outbound and inbound | Two messages are stored |
| `SharedTenancyWorkerTest`, `TenantScopeTest`, `OctaneContextBleedTest` | Shared mode, deliveries of A and B, a tenant manager that records its calls; work that throws; two requests in one application | Each delivery is sent with its own tenant active. `deactivate` follows every `activate`, also after an exception. Nothing carries over to the next request. |
| `SeparateDbRoutingTest` | Two real tenant databases, dynamic `tenant` connection | Each tenant is written to its own database. `SeparateDbWorkerTest` does the same for deliveries, and `ConnectionIdentityMismatchTest` for a deliberately mis-pointed connection. |
| `InboxProcessingTransactionTest` | A processor that begins a transaction and does not close it, or commits the one it was given | Everything still open is rolled back and the message is dead-lettered as `transaction_leak`. What a processor committed itself cannot be undone. |
| `InboundTenantSpoofTest` | Body contains `"tenant_id":"B"` and the route says A | Stored under A, or rejected if A is unknown. Never stored under B. |
| `BulkCommandScopeTest` | `outbox:retry-dead-letters` without `--tenant` in shared mode | Exit code 2 with a message requiring `--tenant` or `--all-tenants` |
