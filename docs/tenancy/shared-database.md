# Shared-Database Tenancy

## Topology

```mermaid
flowchart LR
    subgraph App["Host app (request for tenant A or B)"]
        R1["Request tenant A"] --> Rec["OutboxRecorder<br/>TenantContext(A, 'mysql')"]
        R2["Request tenant B"] --> Rec2["OutboxRecorder<br/>TenantContext(B, 'mysql')"]
    end
    subgraph DB["Shared database (connection 'mysql')"]
        Biz[("orders<br/>tenant_id A|B")]
        Out[("outbox_messages / deliveries / attempts<br/>tenant_id A|B")]
        Ep[("webhook_endpoints<br/>tenant_id A|B")]
    end
    subgraph Workers["outbox:work (no --tenant)"]
        W["Claim across all tenants<br/>→ per row: TenantContext(row.tenant_id)"]
    end
    Rec --> Biz
    Rec --> Out
    Rec2 --> Biz
    Rec2 --> Out
    Rec -.plan: endpoints WHERE tenant_id=A.-> Ep
    W --> Out
    W -.load endpoint WHERE id=? AND tenant_id=row.tenant_id.-> Ep
```

## Requirements and how they are met

| Requirement | Mechanism |
|---|---|
| `tenant_id` on tenant-owned records | Every LRM table has `tenant_id NOT NULL` ([schema-specification](../database/schema-specification.md)) |
| Tenant-scoped uniqueness | Unique keys start with `tenant_id`: idempotency `(tenant_id, producer, key)`, endpoint name `(tenant_id, name)`, inbox `(tenant_id, source, key)`. Global keys (`id`, `(message_id, endpoint_id)`, `(delivery_id, attempt_number)`) are UUID-based and need no tenant. |
| Tenant-scoped queries | Every repository query that reads tenant-owned rows by a business identifier includes `tenant_id = :ctx.tenantId`. Lookups by primary key also include `tenant_id`, so a leaked id from another tenant returns nothing. |
| Tenant-aware repositories | `TenantContext` is the first parameter of every repository method. There is no default argument. |
| Explicit tenant context | `TenantContextResolver::current()` must return a context or throw `TenantContextMissing`. Recording without a tenant is impossible in `shared` mode. |
| Cross-tenant isolation tests | [tenant-isolation](tenant-isolation.md) |

## Planning in shared mode

`SELECT … FROM webhook_endpoints WHERE tenant_id = :tenant AND archived_at IS NULL`. An endpoint can only ever receive its own tenant's messages. The delivery's `tenant_id` is copied from the message, never from the endpoint row and never from input. A consistency assertion in the planner (`endpoint.tenant_id === message.tenant_id`, otherwise `TenantIsolationViolation`) guards against repository bugs.

## Workers in shared mode

- `outbox:work` without `--tenant` claims across all tenants. For each claimed row the pipeline builds `TenantContext(row.tenant_id, lrmConnection)`, calls the optional `TenantDatabaseManager::activate()` hook (for hosts whose listeners or processors need global tenant state), processes the row, and calls `deactivate()` in a `finally` block.
- `outbox:work --tenant=A --tenant=B` adds `tenant_id IN (…)` to the claim. Use it for dedicated capacity or for isolating a noisy tenant. See the optional index in [indexes-and-constraints](../database/indexes-and-constraints.md#3-outbox_deliveries-hot-table).

## Noisy-neighbour behavior

Claiming orders by `available_at`, so a tenant that records 1M messages ahead of others delays them by the time needed to drain that backlog (OD-08). Mitigations, in order: run more workers, pin a pool to the noisy tenant and another pool to everyone else (`--exclude-tenant=A`), and rely on the circuit breaker for failing endpoints, because deferrals free the workers.
