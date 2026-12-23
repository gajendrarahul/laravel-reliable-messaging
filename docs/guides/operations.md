# Operations

Alerts, triage by failure code and procedures are in the [operational runbook](../release/operational-runbook.md). All command options are in the [command reference](../api/artisan-commands.md).

## Processes

Run at least two of each worker you need under Supervisor, systemd or Kubernetes:

```bash
php artisan outbox:work --max-time=3600 --memory=256
php artisan inbox:work --max-time=3600 --memory=256
```

Stop them with `SIGTERM` and allow at least 30 seconds (inbox: `inbox.lease_seconds`) before killing. Restart them after each deploy, after migrations.

## Schedule

<!-- example: schedule -->
```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('outbox:recover-expired')->everyMinute()->withoutOverlapping();
Schedule::command('outbox:prune')->hourly();
Schedule::command('inbox:prune')->hourly();
```

## Health and status

```bash
php artisan messaging:health --json
php artisan outbox:status
```

`messaging:health` exits 0 (ok), 1 (warning), 2 (critical) or 3 (unknown). A web node that only receives webhooks can use `--profile=inbox`.

## Metrics with Prometheus

Metrics are off by default. Bind a `MetricsRecorder` to send them anywhere. This adapter uses [`promphp/prometheus_client_php`](https://github.com/PromPHP/prometheus_client_php), which you install yourself. Use a shared storage such as Redis so that all processes add to the same numbers.

<!-- example: prometheus -->
```php
use Gajendrarahul\ReliableMessaging\Contracts\MetricsRecorder;
use Prometheus\CollectorRegistry;

final class PrometheusRecorder implements MetricsRecorder
{
    public function __construct(private CollectorRegistry $registry) {}

    public function increment(string $name, array $labels = [], float $by = 1): void
    {
        $this->registry->getOrRegisterCounter('', $name, $name, array_keys($labels))->incBy($by, array_values($labels));
    }

    public function gauge(string $name, float $value, array $labels = []): void
    {
        $this->registry->getOrRegisterGauge('', $name, $name, array_keys($labels))->set($value, array_values($labels));
    }

    public function observe(string $name, float $value, array $labels = []): void
    {
        $this->registry->getOrRegisterHistogram('', $name, $name, array_keys($labels))->observe($value, array_values($labels));
    }
}
```

Tell the container how to build the registry, in a service provider:

<!-- example: prometheus-binding -->
```php
use Prometheus\CollectorRegistry;
use Prometheus\Storage\Redis;

app()->singleton(CollectorRegistry::class, fn () => new CollectorRegistry(
    new Redis(['host' => config('database.redis.default.host')]),
));
```

In `config/reliable-messaging.php`, **replace the whole `observability` section** with this one. Every key is listed, so nothing goes missing.

<!-- example: prometheus-config -->
```php
// config/reliable-messaging.php
return [
    'observability' => [
        'log_channel' => null,
        'log_level' => 'debug',
        'metrics_recorder' => PrometheusRecorder::class,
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
```

The metric names, labels and suggested alerts are in [metrics](../observability/metrics.md). In `separate` tenancy, also schedule `outbox:status --all-tenants --metrics` to set the backlog gauges.
