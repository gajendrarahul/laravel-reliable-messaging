# Inbox API

## Route

The route is opt-in (`inbox.route.enabled = true`):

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
        'max_attempts'  => 12,
        'store_headers' => ['user-agent', 'webhook-id', 'webhook-timestamp', 'content-type'],
    ],
],
```

Validation at boot: a verifier must be set (there is **no** "none" option), at least one secret or a bound provider, a known idempotency strategy, and `body_hash` only when explicitly configured.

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
    InboxController->>InboxController: 2. Content-Type application/json, valid UTF-8 JSON object else 415/400
    InboxController->>InboxController: 3. source "stripe" configured? else 404
    InboxController->>Tenancy: 4. forInboundRequest(routing data only)
    Tenancy-->>InboxController: TenantContext or null → 404
    InboxController->>Verifier: 5. verify(request, source, secrets(tenant))
    Verifier-->>InboxController: rejected → 401 (generic body)  |  verified(externalId, signedAt)
    Note over InboxController: 6. replay window: abs(app clock − signedAt) ≤ 300 s, checked by the verifier (NTP required)
    InboxController->>InboxController: 7. derive idempotency key + event type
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

## Responses

| Situation | Status | Body |
|---|---|---|
| Stored (new) | 202 | `{"status":"accepted","inbox_message_id":"<uuid>"}` |
| Duplicate (any status) | 202 | `{"status":"duplicate","inbox_message_id":"<uuid>"}` |
| Body too large | 413 | `{"error":"payload_too_large"}` |
| Not JSON or invalid UTF-8 | 400 / 415 | `{"error":"invalid_payload"}` / `{"error":"unsupported_media_type"}` |
| Unknown source or tenant | 404 | `{"error":"not_found"}` (identical bodies, so they cannot be used to enumerate tenants) |
| Verification failed (any reason) | 401 | `{"error":"unauthorized"}`. The specific reason is logged only. |
| Missing idempotency key (strategy `header`, header absent) | 400 | `{"error":"missing_idempotency_key"}` |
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
| `Illuminate\Database\QueryException` with deadlock or serialization failure (`40001`, `40P01`, MySQL 1213) | Rollback, then retry (transient). The failure code is `db_deadlock`. |
| Any other `Throwable` | Rollback, then retry until `max_attempts`, then `dead_lettered`. `failure_code = processor_exception`. The error message is redacted and truncated. |

The [idempotency](../reliability/idempotency.md#inbox-idempotency) document describes the transaction in detail and its limitations.
