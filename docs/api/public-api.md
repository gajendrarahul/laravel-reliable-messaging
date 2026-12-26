# Public API

The public API is deliberately small. Everything listed here is covered by semver from 1.0. Everything else is `@internal`.

## Surface

| Surface | Items |
|---|---|
| Facade | `Messaging` (see [facade-design](facade-design.md)) |
| Host-implemented contracts | `OutboxableEvent`, `InboxProcessor`, `TenantContextResolver`, `TenantConnectionResolver`, `TenantDatabaseManager`, optionally `RetryPolicy`, `InboundSignatureVerifier`, `InboundSecretProvider`, `MetricsRecorder` |
| Value objects | `TenantContext`, `RecordOptions`, `RecordedMessage`, `EndpointDefinition`, `EndpointView`, `DeadLetterFilter`, `InboxMessage`, `ProcessingContext` |
| Exceptions | The hierarchy in [contracts](contracts.md#exception-hierarchy) |
| Events | [event-contracts](event-contracts.md) |
| Commands | [artisan-commands](artisan-commands.md) |
| Config | `config/reliable-messaging.php` keys (below) |
| Database schema | Table and column names are **not** public API. Hosts must not write to LRM tables. Read-only reporting queries are tolerated, but columns can change in minor versions (additively). |

## Usage

### Record a message

```php
use Gajendrarahul\ReliableMessaging\Contracts\OutboxableEvent;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;

final class OrderPlaced implements OutboxableEvent
{
    use \Gajendrarahul\ReliableMessaging\Support\RecordsAsOutboxEvent;
    public function __construct(private Order $order) {}
    public function eventType(): string { return 'order.placed'; }
    public function aggregateType(): string { return 'order'; }
    public function aggregateId(): string { return (string) $this->order->id; }
    public function payload(): array { return ['id' => $this->order->id, 'total' => $this->order->total_cents]; }
    public function idempotencyKey(): ?string { return 'order.placed:'.$this->order->id; }
}

Messaging::transaction(function () use ($order) {
    $order->save();
    $recorded = Messaging::record(new OrderPlaced($order));
});
```

### Manage endpoints

```php
$endpoint = Messaging::endpoints()->create($tenant, new EndpointDefinition(
    name: 'erp-production',
    url: 'https://erp.example.com/hooks/lrm',
    eventTypes: ['order.*', 'invoice.paid'],
    timeoutSeconds: null,                 // use default
), actor: 'user:42');
$endpoint->secret;                         // plaintext "whsec_…" returned ONCE at creation; never retrievable again
Messaging::endpoints()->rotateSecret($tenant, $endpoint->id, overlapSeconds: 86400, actor: 'user:42');
Messaging::endpoints()->disable($tenant, $endpoint->id, actor: 'user:42');
Messaging::endpoints()->archive($tenant, $endpoint->id, actor: 'user:42', reason: 'customer churned');
```

### Inspect and replay dead letters

```php
$items = Messaging::deadLetters()->outbound($tenant, new DeadLetterFilter(endpointId: $id, since: now()->subDay()), limit: 100);
Messaging::deadLetters()->replayOutbound($tenant, $deliveryIds, actor: 'user:42', reason: 'endpoint fixed', attemptBudget: 5, spreadSeconds: 60);
```

### Process inbound webhooks

```php
// config/reliable-messaging.php → inbox.processors
'processors' => [
    'stripe' => [
        'invoice.paid' => App\Webhooks\InvoicePaidProcessor::class,
        '*'            => App\Webhooks\StripeFallbackProcessor::class,
    ],
],
```

### Test

```php
Messaging::fake();
// … exercise code …
Messaging::assertRecorded(OrderPlaced::class, fn (OrderPlaced $e) => $e->aggregateId() === '42');
```

The test classes (`Messaging::fake()`, `Testing\FakeTransport`, `Testing\InboxRequestFactory`, `Testing\FrozenClock`) are described in [test-utilities](../testing/test-utilities.md). The route middleware alias `messaging.correlation` starts a correlation context for a request and sends `X-Correlation-Id` back.

## Configuration keys (top level)

| Key | Purpose |
|---|---|
| `producer` | The producer name (default `config('app.name')` slugified) |
| `database.connection`, `database.table_prefix`, `database.mysql.lock_wait_timeout`, `database.pgsql.lock_timeout`, `database.pgsql.statement_timeout` | Placement and timeouts |
| `tenancy.mode`, `tenancy.resolvers.{context,connection,manager}` (class names), `tenancy.purge_on_deactivate`, `tenancy.max_open_tenant_connections`, `tenancy.failed_tenant_backoff_seconds`, `tenancy.business_connection_per_tenant` | Tenancy |
| `outbox.max_payload_bytes`, `outbox.max_metadata_bytes` | Recording. The transaction requirement is not configurable. |
| `delivery.*` | batch_size, lease_seconds, lease_safety_margin (30), poll_min_sleep_ms, poll_max_sleep_ms, recovery_interval_seconds, recovery_batch (100), endpoint_disabled_defer_seconds, max_deferral_seconds (604800), idle_disconnect_seconds (300), max_consecutive_internal_errors (50) |
| `http.*` | timeout_seconds, connect_timeout_seconds, max_response_bytes, response_excerpt_bytes, user_agent, proxy, ca_bundle |
| `retry.*` | initial_delay_seconds, multiplier, max_delay_seconds, max_attempts, honor_retry_after, retry_after_max_seconds, status_overrides |
| `circuit_breaker.*` | enabled, failure_threshold, open_seconds, max_open_seconds, probe_lease_seconds |
| `security.*` | allow_insecure_http, allowed_ports, allowed_cidrs, extra_blocked_cidrs, signature_tolerance_seconds, secret_rotation_overlap_seconds, include_tenant_id_in_envelope |
| `inbox.*` | route (enabled, prefix, middleware, tenant_parameter), max_body_bytes, lease_seconds, max_attempts, unhandled_event_policy, mysql_lock_wait_timeout, sources, processors |
| `retention.*` | delivered_days, inbox_processed_days, attempts_follow_parent (always true) |
| `redis.*` | enabled, connection, key_prefix |
| `observability.*` | log_channel, log_level, metrics_recorder, backlog_collect_interval_seconds, metric_labels.event_type (bool, default false), events.delivery_succeeded (bool, default true), trust_incoming_correlation (bool, default false) |

`ConfigValidator` validates every key at boot in console contexts (workers and commands) and lazily on first use in web contexts. Invalid configuration throws `InvalidConfiguration` and names the offending key.
