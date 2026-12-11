# Tenancy Overview

LRM **integrates** with the host's tenancy. It does not manage tenants (ADR-019). Three modes are available, selected with `reliable-messaging.tenancy.mode`:

| Mode | Tables live in | `tenant_id` value | Resolvers the host must provide |
|---|---|---|---|
| `single` (default) | The LRM connection | `default` | none |
| `shared` | One shared database | The host's tenant id (ASCII, ≤ 64) | `TenantContextResolver` |
| `separate` | **Each tenant's own database** | The host's tenant id (stored too, as defense in depth) | `TenantContextResolver`, `TenantConnectionResolver`, `TenantDatabaseManager` |

## Core rule

> Tenant identity and the tenant's database connection are resolved **explicitly** into a `TenantContext` value before **every** LRM database operation, and passed as an argument. LRM has no hidden global "current tenant" inside its own code.

- In web requests, `TenantContextResolver::current()` builds the context from host state (for example the host's tenancy package).
- In workers, the context is built **from the row being processed** (shared mode) or from the tenant iteration (separate mode). It is never inherited from the previous item.
- Every repository method's first parameter is `TenantContext` (the `TenantAwareRepository` rule, [contracts](../api/contracts.md#tenantawarerepository-internal-marker)).

## Contracts

| Contract | Responsibility | Default implementation |
|---|---|---|
| `TenantContextResolver` | Determine the tenant for recording (`current()`) and for inbound requests (`forInboundRequest()`) | `SingleTenantResolver` (always `default`) |
| `TenantConnectionResolver` | Map a tenant id to a Laravel connection name | `ConfigTenantConnectionResolver` (always the configured connection) |
| `TenantDatabaseManager` | Enumerate tenants for workers; activate and deactivate a tenant connection; run tenant migrations | `NullTenantDatabaseManager` (one tenant, `default`) |
| `TenantAwareRepository` | A marker for repositories that require `TenantContext` | All LRM repositories |

Full signatures are in [contracts](../api/contracts.md).

## Choosing a mode

| Consideration | shared | separate |
|---|---|---|
| Atomicity with business data | Yes, if the business tables are in the same database | Yes, tables are in the tenant database |
| Worker efficiency | One claim query covers all tenants | One claim per tenant per cycle, plus connection switching |
| Isolation strength | Logical (`tenant_id` predicates) | Physical (separate databases) plus logical |
| Number of tenants | Unbounded | Practical limit set by the worker's cycle time and the connection budget (thousands need tenant pinning across worker pools) |

**Hybrid layouts are not supported**, for example tenant business data in tenant databases with LRM tables in the central database. They cannot be atomic (ADR-001, ADR-019). `ConfigValidator` rejects `mode=shared` when the host declares (through `tenancy.business_connection_per_tenant = true`) that its business data is per-tenant.

## Documents

[shared-database](shared-database.md) · [separate-database](separate-database.md) · [tenant-context](tenant-context.md) · [connection-management](connection-management.md) · [tenant-isolation](tenant-isolation.md)
