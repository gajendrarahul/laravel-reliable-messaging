<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Laravel Reliable Messaging
|--------------------------------------------------------------------------
|
| Every key and default here comes from docs/api/public-api.md
| ("Configuration keys") and docs/architecture/architecture-overview.md
| (section 7). Defaults the docs leave open are recorded as OD-10 in
| docs/architecture/open-decisions.md.
|
| This file deliberately reads no environment variables. Hosts override
| values after publishing it (php artisan vendor:publish
| --tag=reliable-messaging-config). Every key is checked when the
| application starts.
|
*/

return [

    // Logical name of the recording application. It scopes outbox
    // idempotency keys. null = config('app.name'), slugified.
    'producer' => null,

    'database' => [
        // null = the application's default connection. In shared mode this
        // must be the same connection the host uses for its business data.
        'connection' => null,
        'table_prefix' => '',
        'mysql' => [
            // Seconds. Applied by LRM worker sessions only.
            'lock_wait_timeout' => 5,
        ],
        'pgsql' => [
            // Seconds. SET LOCAL inside LRM-owned transactions only.
            // Inbox processing (T8) sets lock_timeout only.
            'lock_timeout' => 5,
            'statement_timeout' => 30,
        ],
    ],

    'tenancy' => [
        // single | shared | separate
        'mode' => 'single',
        // Class names. null = the default implementation for the mode.
        'resolvers' => [
            'context' => null,
            'connection' => null,
            'manager' => null,
        ],
        'purge_on_deactivate' => true,
        'max_open_tenant_connections' => 10,
        'failed_tenant_backoff_seconds' => 60,
        // true makes mode=shared invalid (business data lives per tenant).
        'business_connection_per_tenant' => false,
    ],

    'outbox' => [
        // Recording always requires an open transaction. That is not configurable.
        'max_payload_bytes' => 262144,
        'max_metadata_bytes' => 8192,
    ],

    'delivery' => [
        'batch_size' => 10,
        // Must be >= http.connect_timeout_seconds + http.timeout_seconds + lease_safety_margin.
        'lease_seconds' => 60,
        'lease_safety_margin' => 30,
        'poll_min_sleep_ms' => 250,
        'poll_max_sleep_ms' => 5000,
        'recovery_interval_seconds' => 30,
        'recovery_batch' => 100,
        'endpoint_disabled_defer_seconds' => 300,
        // A delivery held back this long by an open circuit or a disabled
        // endpoint, with no attempt in between, is dead-lettered. 7 days.
        'max_deferral_seconds' => 604800,
        'idle_disconnect_seconds' => 300,
        'max_consecutive_internal_errors' => 50,
    ],

    'http' => [
        'timeout_seconds' => 15,
        'connect_timeout_seconds' => 5,
        'max_response_bytes' => 65536,
        'response_excerpt_bytes' => 2048,
        'user_agent' => 'LaravelReliableMessaging/1.x',
        'proxy' => null,
        // TLS verification is always on. This only selects the CA bundle.
        'ca_bundle' => null,
    ],

    'retry' => [
        'initial_delay_seconds' => 5,
        'multiplier' => 2,
        'max_delay_seconds' => 3600,
        'max_attempts' => 12,
        'honor_retry_after' => true,
        'retry_after_max_seconds' => 3600,
        // Status codes only, for example ['409' => 'transient'].
        'status_overrides' => [],
    ],

    'circuit_breaker' => [
        // Disable for diagnostics only. Health reports a WARNING when false.
        'enabled' => true,
        'failure_threshold' => 5,
        'open_seconds' => 60,
        'max_open_seconds' => 900,
        // null = delivery.lease_seconds.
        'probe_lease_seconds' => null,
    ],

    'security' => [
        'allow_insecure_http' => false,
        'allowed_ports' => [443],
        'allowed_cidrs' => [],
        'extra_blocked_cidrs' => [],
        'signature_tolerance_seconds' => 300,
        'secret_rotation_overlap_seconds' => 86400,
        'include_tenant_id_in_envelope' => false,
    ],

    'inbox' => [
        'route' => [
            'enabled' => true,
            'prefix' => 'webhooks',
            // Do not add session, CSRF or auth middleware.
            'middleware' => ['api'],
            // true = POST /{prefix}/{tenant}/{source}
            'tenant_parameter' => false,
        ],
        'max_body_bytes' => 1048576,
        'lease_seconds' => 300,
        'max_attempts' => 12,
        // dead_letter | skip
        'unhandled_event_policy' => 'dead_letter',
        // Seconds. null = database.mysql.lock_wait_timeout.
        'mysql_lock_wait_timeout' => null,
        // See docs/api/inbox-api.md "Source definition".
        'sources' => [],
        // [source => [event_type|'*' => processor class]]
        'processors' => [],
    ],

    'retention' => [
        // Dead letters are never pruned automatically.
        'delivered_days' => 7,
        // Must be at least the sender's retry horizon.
        'inbox_processed_days' => 30,
        // Attempts are always pruned with their parent. Not configurable.
        'attempts_follow_parent' => true,
    ],

    'redis' => [
        // Optional wake-up signal only. Redis is never authoritative.
        'enabled' => false,
        'connection' => 'default',
        'key_prefix' => 'lrm:',
    ],

    'observability' => [
        // null = the application's default log channel.
        'log_channel' => null,
        // debug | info (info also logs each successful delivery at INFO).
        'log_level' => 'debug',
        // Class name. null = NullMetricsRecorder.
        'metrics_recorder' => null,
        'backlog_collect_interval_seconds' => 30,
        'metric_labels' => [
            'event_type' => false,
        ],
        'events' => [
            'delivery_succeeded' => true,
        ],
        'trust_incoming_correlation' => false,
    ],

];
