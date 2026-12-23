# Inbox API

## Route

LRM registers the route when at least one source is configured and `inbox.route.enabled` is `true` (the default). An application without inbox sources gets no route:

```
POST /{inbox.route.prefix = "webhooks"}/{source}            (tenant from host / middleware)
POST /{prefix}/{tenant}/{source}                            (when inbox.route.tenant_parameter = true)
```
Middleware: `inbox.route.middleware` (default `['api']`). **Do not** add session, CSRF or auth middleware. Hosts can add throttling (`throttle:webhooks`). Hosts can instead register the route themselves with `Route::post(..., InboxController::class)`.

## Source definition (config)

```php
'sources' => [
    'stripe' => [
        'verifier'      => 'standard_webhooks_v1',          // or a class implementing InboundSignatureVerifier
        'secrets'       => [env('STRIPE_WEBHOOK_SECRET')],  // multiple allowed for rotation; or bind InboundSecretProvider
        'idempotency'   => ['strategy' => 'header', 'header' => 'webhook-id'],  // header | payload_path | body_hash
        'event_type'    => ['from' => 'payload_path', 'path' => 'type'],        // or ['from' => 'header', 'header' => '…'] or null
        'tenant'        => 'route',            // route | host | fixed:<id>  (default resolver behaviour; custom resolver may ignore)
        'max_attempts'  => 12,                 // default: inbox.max_attempts
        'secrets_shared_by_tenants' => false,  // true accepts one secret for several tenants, see below
        'store_headers' => ['user-agent', 'webhook-id', 'webhook-timestamp', 'content-type'],  // default: content-type, user-agent
    ],
],
```

Validation at boot: a verifier must be set (there is **no** "none" option), at least one secret (the list may be empty only when the host binds its own `InboundSecretProvider`), and an idempotency strategy named explicitly. There is no default strategy, so `body_hash` is never chosen by accident (OD-21). With the Standard Webhooks verifier the `header` strategy takes `webhook-id` only, because no other header is signed (I-101).

The signature does not cover the tenant. When several tenants can receive (`tenancy.mode` is not `single`, or `inbox.route.tenant_parameter` is on), the boot refuses a source whose secrets come from the configuration, because a request captured on its way to one tenant could be replayed to another (I-102). Bind an `InboundSecretProvider` with a secret per tenant, or give the source a `fixed:<id>` tenant. `secrets_shared_by_tenants => true` accepts the risk, for a sender that has one secret for all tenants.

## Incoming webhook lifecycle

```mermaid
sequenceDiagram
    autonumber
    participant Sender
    participant InboxController
    participant Tenancy as TenantContextResolver
    participant Verifier as InboundSignatureVerifier
    participant DB
    participant InboxWorker
    participant InboxProcessor
    Sender->>InboxController: POST /webhooks/stripe (headers, body)
    InboxController->>InboxController: 1. Content-Length / streamed size ≤ inbox.max_body_bytes else 413
    InboxController->>InboxController: 2. Content-Type application/json else 415 (the body is not parsed yet)
    InboxController->>InboxController: 3. source "stripe" configured? else 404
    InboxController->>Tenancy: 4. forInboundRequest(routing data only)
    Tenancy-->>InboxController: TenantContext or null → 404
    InboxController->>Verifier: 5. verify(request, source, secrets(tenant))
    Verifier-->>InboxController: rejected → 401 (generic body)  |  verified(externalId, signedAt)
    Note over InboxController: 6. replay window: abs(app clock − signedAt) ≤ 300 s, checked by the verifier (NTP required)
    InboxController->>InboxController: 7. body is a UTF-8 JSON object else 400, then derive idempotency key (missing = 400) + event type
    InboxController->>DB: 8. T7 INSERT … ON CONFLICT/ON DUPLICATE KEY (duplicate_count+1) ; COMMIT
    alt DB error
        InboxController-->>Sender: 503 (sender retries; nothing acknowledged)
    else stored (new or duplicate)
        InboxController-->>Sender: 202 {"status":"accepted"|"duplicate","inbox_message_id":"…"}
    end
    Note over InboxController,DB: response is sent only after COMMIT
    InboxWorker->>DB: claim pending inbox rows (SKIP LOCKED), lease
    InboxWorker->>DB: T8 BEGIN; SELECT row FOR UPDATE WHERE id AND lease_token AND status='processing'
    InboxWorker->>InboxProcessor: process(message, context)  — host writes on same connection
    InboxWorker->>DB: UPDATE status='processed'; INSERT inbox_attempts; COMMIT
```

The body is parsed only after its signature was verified, so an unknown sender cannot make LRM parse anything (I-67). The `LimitInboxBody` middleware on LRM's route refuses an oversized body before it is read; `InboxIngestor` checks the size again.

## Responses

| Situation | Status | Body |
|---|---|---|
| Stored (new) | 202 | `{"status":"accepted","inbox_message_id":"<uuid>"}` |
| Duplicate (any status) | 202 | `{"status":"duplicate","inbox_message_id":"<uuid>"}` |
| Body too large | 413 | `{"error":"payload_too_large"}` |
| Not JSON or invalid UTF-8 | 400 / 415 | `{"error":"invalid_payload"}` / `{"error":"unsupported_media_type"}` |
| Unknown source or tenant | 404 | `{"error":"not_found"}` (identical bodies, so they cannot be used to enumerate tenants) |
| Verification failed (any reason) | 401 | `{"error":"unauthorized"}`. The specific reason is logged only. |
| Missing or unusable idempotency key (header or payload path absent, control characters, bad UTF-8) | 400 | `{"error":"missing_idempotency_key"}` |
| Database unavailable | 503 | `{"error":"temporarily_unavailable"}` with `Retry-After: 30` |

## Processing

- Processor routing: `inbox.processors[source][event_type]`, then `inbox.processors[source]['*']`, then no processor. With no processor, `unhandled_event_policy` applies (`dead_letter`, the default, or `skip`).
- `ProcessingContext` provides `tenant(): TenantContext`, `connectionName(): string`, `attempt(): int`, `correlationId(): string`, `inboxMessageId(): string`, and `messageContext(): MessageContext` (causation = inbox message id, used automatically by `Messaging::record()` inside the processor).
- The processor is resolved from the container per message (fresh instance). Processors must be stateless.
- The processing transaction runs at READ COMMITTED on MySQL (set by LRM) and at the engine default on PostgreSQL. Processors that need stronger isolation can lock rows explicitly.

## Errors raised by processors

| Thrown | Result |
|---|---|
| nothing | `processed` |
| `PermanentProcessingFailure` | Rollback, then `dead_lettered`, outcome `permanent_failure`, `failure_code = processor_permanent` |
| `InvalidPayload` (the stored payload cannot be read) | Rollback, then `dead_lettered`, `failure_code = invalid_payload` (permanent) |
| nothing, or anything, but the transaction LRM opened is no longer at the level it was | Rollback of everything left open, then `dead_lettered`, `failure_code = transaction_leak` (configuration) |
| `Illuminate\Database\QueryException` with deadlock or serialization failure (`40001`, `40P01`, MySQL 1213) | Rollback, then retry (transient). The failure code is `db_deadlock`. |
| Any other `Throwable` | Rollback, then retry until `max_attempts`, then `dead_lettered`. `failure_code = processor_exception`. The error message is redacted and truncated. |

A message with no processor and the policy `dead_letter` goes to `dead_lettered` with `failure_code = no_processor` (configuration).

The [idempotency](../reliability/idempotency.md#inbox-idempotency) document describes the transaction in detail and its limitations.
