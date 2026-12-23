# Tenant Context

## The value object

```php
final readonly class TenantContext
{
    public function __construct(
        public string $tenantId,        // ASCII, 1..64 chars, validated: ^[A-Za-z0-9._:-]{1,64}$
        public string $connectionName,  // Laravel connection name used for ALL LRM statements for this tenant
    ) {}
}
```

It is immutable. There is no setter and no static "current" holder inside LRM.

## Resolution points

| Situation | How the context is obtained | Failure |
|---|---|---|
| `Messaging::record()` | `TenantContextResolver::current()`, or the explicit `RecordOptions::forTenant($ctx)` | `TenantContextMissing` (shared and separate modes) |
| `EndpointManager` calls | Explicit `TenantContext` argument, or `current()` | Same |
| Inbound request | `TenantContextResolver::forInboundRequest(Request, SourceDefinition)`, which uses **routing data only** (route parameters, host) | Returns `null`, which gives HTTP 404 |
| Outbox worker, shared mode | `new TenantContext($row->tenant_id, $lrmConnection)` per claimed row | n/a |
| Outbox worker, separate mode | From `TenantDatabaseManager::tenants()` + `TenantConnectionResolver` | Per-tenant error backoff |
| Inbox processor | `ProcessingContext::tenant()` handed to the processor | n/a |

## Tenant-aware worker lifecycle

```mermaid
sequenceDiagram
    autonumber
    participant Worker
    participant TDM as TenantDatabaseManager
    participant TCR as TenantConnectionResolver
    participant ClaimStrategy
    participant DeliveryPipeline
    loop every cycle
        Worker->>TDM: tenants()
        loop each tenant T (round-robin)
            Worker->>TCR: connectionFor(T) → "tenant_t"
            Worker->>TDM: activate(TenantContext(T,"tenant_t"))
            Note over Worker: try {
            Worker->>ClaimStrategy: recoverIfDue(ctx) ; claim(ctx, batch)
            loop each leased delivery
                Worker->>DeliveryPipeline: process(ctx, delivery)
                Note over DeliveryPipeline: events carry tenantId=T;<br/>listeners run with host state for T
            end
            Note over Worker: } finally {
            Worker->>TDM: deactivate(ctx)  — ALWAYS, even on exception
            Worker->>Worker: assert no open transaction on "tenant_t" (else rollback + log CRITICAL)
            Note over Worker: }
        end
        Worker->>Worker: adaptive sleep if nothing claimed
    end
```

In shared mode, the outer loop is a single pseudo-tenant iteration. `activate` and `deactivate` wrap **each row** using `row.tenant_id`.

## Leak prevention rules

1. **No ambient state in LRM code.** Contexts are parameters.
2. **`finally` deactivation.** Implemented once in `TenantScope::run(TenantContext, callable)` and used by every worker path. Unit tests force exceptions inside the callable and assert that `deactivate` ran.
3. **Transaction hygiene.** An inbox processor must leave the transaction level as it found it. If it does not, or if it throws, everything still open is rolled back before the next item, and a changed level dead-letters the message as `transaction_leak`. Host code can also leave a transaction open elsewhere, typically in a synchronous event listener. `TransactionGuard` rolls that back, on LRM's connection, after each event published by an LRM transaction, after each stage of the delivery pipeline, and in both workers before each batch and after each item. It logs `messaging.transaction_leak` (CRITICAL) and the worker continues; what the listener wrote in that transaction is lost (`ListenerLeavesTransactionOpenTest`). Only transactions opened through Laravel's connection are seen, not a raw `BEGIN`.
4. **Events carry the tenant explicitly.** Listeners must use `$event->tenantId`, not host global state, if they run queued. Synchronous listeners do run inside `activate()`.
5. **Octane and long-lived workers.** `MessagingManager` and the resolvers are bound as scoped. `OctaneContextBleedTest` runs two sequential "requests" for different tenants in one process and asserts that no context bleeds through.
