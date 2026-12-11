# Separate-Database Tenancy

## Topology

```mermaid
flowchart LR
    subgraph Central["Central database (host-owned)"]
        T[("tenants registry")]
    end
    subgraph TA["Tenant A database (connection 'tenant_a')"]
        BA[("orders")]
        OA[("LRM tables ×8")]
    end
    subgraph TB["Tenant B database (connection 'tenant_b')"]
        BB[("orders")]
        OB[("LRM tables ×8")]
    end
    Req["Request for tenant A"] -->|"TenantContext(A,'tenant_a')<br/>one transaction"| BA
    Req --> OA
    TDM["TenantDatabaseManager::tenants()"] --> T
    W["outbox:work"] --> TDM
    W -->|"activate(A) → claim/process → deactivate(A)"| OA
    W -->|"activate(B) → claim/process → deactivate(B)"| OB
```

No LRM table exists in the central database. A central outbox **cannot** be atomic with tenant business writes, because they would be two databases and therefore two transactions (ADR-019).

## Required host implementations

| Contract | Responsibility in this mode |
|---|---|
| `TenantContextResolver::current()` | Return `TenantContext(tenantId, connectionName)` for the active request or job. Must agree with the connection the host uses for business writes. |
| `TenantConnectionResolver::connectionFor(tenantId)` | Return the Laravel connection name for the tenant, for example `tenant_a`, or a dynamically configured `tenant` connection. |
| `TenantDatabaseManager::tenants()` | Yield the tenant ids that workers should serve (active tenants only). Called once per worker cycle. Can be paginated or lazy. |
| `TenantDatabaseManager::activate(TenantContext)` | Make the connection usable: configure `database.connections.{name}` if dynamic, purge and reconnect, initialize host tenancy state if needed. |
| `TenantDatabaseManager::deactivate(TenantContext)` | Undo host tenancy state. Optionally `DB::purge()` the connection (see [connection-management](connection-management.md)). |
| `TenantDatabaseManager::migrate(TenantContext)` | Run LRM's migrations on the tenant database (it can delegate to the host's tenant migration command). |

Adapters for popular tenancy packages are **examples in the documentation only** (P12), not shipped code. This avoids version-coupling with third-party packages.

## Provisioning

1. The host creates the tenant database (its own process).
2. The host runs its tenant migrations, **including LRM's published migrations** (or calls `TenantDatabaseManager::migrate()`).
3. The tenant becomes visible to workers only when `tenants()` returns it. Hosts must return a tenant only **after** migration has completed. Otherwise workers hit "table not found". Workers treat `42P01` (PostgreSQL) and `1146` (MySQL) as a per-tenant error: they log at ERROR, skip the tenant for `tenancy.failed_tenant_backoff_seconds` (default 60), and do not crash.
4. Deprovisioning: the host stops returning the tenant from `tenants()` and drains (optionally running `outbox:status --tenant=X` until it shows 0 pending) before dropping the database.

## Worker behavior

- Without `--tenant`: round-robin over `tenants()`. For each tenant: `activate` → recovery (if due for this tenant) → claim up to `batch_size` → process → `deactivate`. Then the next tenant. When a whole cycle claims nothing, the worker sleeps adaptively.
- With `--tenant=X` (repeatable): only those tenants. Recommended when the tenant count is in the thousands: split tenants across worker pools by hash (`--tenant-shard=3/8`, which means tenants whose `crc32(id) % 8 == 3`).
- Recovery cadence is tracked **per tenant** (last run time stored in worker memory). Each tenant is recovered at least every `recovery_interval_seconds` by some worker, as long as workers cover it, and the scheduled `outbox:recover-expired --all-tenants` is the backstop.

## Wake-up in this mode

The optional Redis wake-up publishes the tenant id. A worker that receives it moves that tenant to the front of its next cycle. Without Redis, latency for a quiet tenant is bounded by the cycle length plus the poll sleep.
