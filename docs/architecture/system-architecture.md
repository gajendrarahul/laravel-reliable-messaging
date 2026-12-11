# System Architecture

## Complete system architecture

```mermaid
flowchart LR
    subgraph Host["Host Laravel application"]
        BL["Business code<br/>(controllers, jobs, services)"]
        TX["DB transaction<br/>(same connection)"]
        Proc["InboxProcessor<br/>implementations"]
        Listeners["Event listeners /<br/>metrics exporters"]
    end

    subgraph LRM["Laravel Reliable Messaging package"]
        Facade["Messaging facade"]
        Recorder["OutboxRecorder"]
        Planner["DeliveryPlanner"]
        EndpointMgr["EndpointManager"]
        Dispatcher["Dispatcher<br/>(outbox:work)"]
        Claim["MessageClaimStrategy<br/>(PostgreSQL | MySQL)"]
        Pipeline["DeliveryPipeline"]
        CB["CircuitBreaker"]
        Retry["RetryPolicy"]
        Signer["SignatureSigner<br/>(HMAC-SHA256)"]
        Guard["SsrfGuard<br/>(DNS resolve + IP pin)"]
        Transport["HttpTransport<br/>(TransportDriver)"]
        InboxCtl["InboxController<br/>POST /webhooks/{source}"]
        Verifier["InboundSignatureVerifier"]
        InboxWorker["InboxWorker<br/>(inbox:work)"]
        Recovery["LeaseRecovery"]
        Obs["Observability<br/>(events, logs, metrics)"]
        Tenancy["Tenancy<br/>(context + connection resolvers)"]
    end

    subgraph DBs["Database: PostgreSQL or MySQL (shared, or one per tenant)"]
        Msg[("outbox_messages")]
        Ep[("webhook_endpoints")]
        Del[("outbox_deliveries")]
        Att[("outbox_attempts")]
        Brk[("outbox_circuit_breakers")]
        In[("inbox_messages")]
        InAtt[("inbox_attempts")]
        Aud[("messaging_audit_log")]
    end

    Redis[("Redis (optional)<br/>wake-up only")]
    Endpoint["External webhook endpoints"]
    Sender["External webhook senders"]

    BL --> TX
    TX --> Facade --> Recorder
    Recorder --> Planner
    Recorder --> Msg
    Planner --> Ep
    Planner --> Del
    Recorder -. "afterCommit wake-up" .-> Redis
    EndpointMgr --> Ep
    EndpointMgr --> Brk
    EndpointMgr --> Aud

    Redis -. "BLPOP wake" .-> Dispatcher
    Dispatcher --> Tenancy
    Dispatcher --> Claim --> Del
    Dispatcher --> Recovery --> Del
    Dispatcher --> Pipeline
    Pipeline --> CB --> Brk
    Pipeline --> Signer
    Pipeline --> Guard --> Transport --> Endpoint
    Pipeline --> Retry
    Pipeline --> Att
    Pipeline --> Msg

    Sender --> InboxCtl --> Verifier
    InboxCtl --> Tenancy
    InboxCtl --> In
    InboxWorker --> Claim
    InboxWorker --> Proc
    Proc --> TX
    InboxWorker --> In
    InboxWorker --> InAtt

    Pipeline --> Obs
    InboxWorker --> Obs
    Obs --> Listeners
```

## Runtime topology

| Process | Started by | Count | Talks to |
|---|---|---|---|
| Web/API requests (host) | The host's PHP-FPM/Octane | Many | DB (recording, inbox ingest), Redis (optional wake-up publish) |
| `outbox:work` | Supervisor/systemd/Kubernetes | 1..N per environment | DB, endpoints (HTTPS), Redis (optional) |
| `inbox:work` | Same | 1..N | DB, and whatever the host processors use |
| `outbox:recover-expired`, `outbox:prune`, `inbox:prune` | Laravel scheduler (recommended every minute, hourly and hourly respectively) | 1 per schedule (`withoutOverlapping` recommended, not required for correctness) | DB |
| `messaging:health`, `outbox:status` | Monitoring / operators | On demand | DB |

Workers already run recovery inline, every `recovery_interval_seconds`. The scheduled `outbox:recover-expired` covers deployments where every worker is down or stuck.

## Data flow summary

1. **Record:** host transaction → `OutboxRecorder` → `outbox_messages` + `DeliveryPlanner` → `outbox_deliveries` (same transaction). After commit: an optional wake-up.
2. **Dispatch:** worker → claim (T2) → per delivery: load endpoint, gate by endpoint state and circuit, begin-attempt (T3), build the envelope, sign, SSRF-resolve and pin, HTTP POST, classify, complete (T4) → events.
3. **Ingest:** sender → `InboxController` → size and content checks → source and tenant from routing → verify signature and timestamp → insert or deduplicate (T7) → 202.
4. **Process:** inbox worker → claim → T8 [lock inbox row → processor (host writes) → mark processed → attempt row] → events.

## Deployment shapes

| Shape | Description | Notes |
|---|---|---|
| Single app, single database | One connection, tenant `default` | The simplest setup. All workers are equivalent. |
| Shared-database SaaS | `tenant_id` on every row | Workers claim across tenants. Optionally pin pools with `--tenant`. |
| Database per tenant | All 8 tables in every tenant database | Workers iterate tenants from `TenantDatabaseManager::tenants()`, or are pinned with `--tenant`. |
| Horizontal workers | N hosts × M processes | Only database connection limits apply. Size `max_connections` ≥ web + workers × tenant connections in use. |
