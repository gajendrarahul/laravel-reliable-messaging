# Endpoints and dead letters

Every call takes a `TenantContext`. Without multi-tenancy, the tenant id is `default`. Every change needs an `actor` and is written to the audit log.

## Manage endpoints

<!-- example: manage -->
```php
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointChanges;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;

$tenant = new TenantContext('default', config('database.default'));

$created = Messaging::endpoints()->create($tenant, new EndpointDefinition(
    name: 'billing',
    url: 'https://billing.example.com/hooks',
    eventTypes: ['invoice.paid', 'order.*'], // exact types, "prefix.*" or "*"
    timeoutSeconds: 10,
), actor: 'user:42');

Messaging::endpoints()->update($tenant, $created->id, EndpointChanges::none()->withEventTypes(['*']), actor: 'user:42');
Messaging::endpoints()->disable($tenant, $created->id, actor: 'user:42');
Messaging::endpoints()->enable($tenant, $created->id, actor: 'user:42');

$all = Messaging::endpoints()->list($tenant); // never includes secrets
```

`EndpointChanges` is built with `with...()` methods, starting from `EndpointChanges::none()`.

- **Disable** keeps deliveries waiting without using attempts.
- **Archive** is permanent and cancels pending deliveries.

## Rotate a secret

<!-- example: rotate -->
```php
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;

$rotated = Messaging::endpoints()->rotateSecret($tenant, $created->id, actor: 'user:42', overlapSeconds: 86400);
```

During the overlap every request carries two signatures, so the receiver can switch secrets without rejecting anything.

<!-- example: archive -->
```php
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;

Messaging::endpoints()->archive($tenant, $created->id, actor: 'user:42', reason: 'customer left');
```

## Internal and local receivers

Requests to private, loopback, link-local and metadata addresses are blocked. To reach an internal receiver, replace the whole `security` section of `config/reliable-messaging.php`, listing exactly what you need:

<!-- example: internal-config -->
```php
// config/reliable-messaging.php
return [
    'security' => [
        'allow_insecure_http' => false,
        'allowed_ports' => [443, 8443],
        'allowed_cidrs' => ['10.20.0.0/24'],
        'extra_blocked_cidrs' => [],
        'signature_tolerance_seconds' => 300,
        'secret_rotation_overlap_seconds' => 86400,
        'include_tenant_id_in_envelope' => false,
    ],
];
```

Plain `http` needs **both** `security.allow_insecure_http` and `allowInsecureHttp: true` on the endpoint. Use it for local development only. Cloud metadata addresses can never be allowed. If you set `http.proxy`, the proxy resolves names, so it must enforce your egress rules.

## Retries, circuits and dead letters

- A 2xx is delivered. Timeouts, network errors, 408, 425, 429 and 5xx are retried with backoff, by default 12 attempts.
- Other 4xx responses, redirects and certificate errors are not retried: the delivery is dead-lettered at once. `retry.status_overrides` can change how a status is treated.
- After five failures in a row, the endpoint's circuit opens and its deliveries wait without using attempts.
- Deliveries to a disabled endpoint wait the same way. A delivery that has waited 7 days without an attempt (`delivery.max_deferral_seconds`) is dead-lettered with the code `deferral_expired`. Replay it when the endpoint is back.

## Inspect and replay

<!-- example: dead-letters -->
```php
use Gajendrarahul\ReliableMessaging\Domain\DeadLetter\DeadLetterFilter;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;

$page = Messaging::deadLetters()->outbound($tenant, new DeadLetterFilter(eventType: 'order.placed'), limit: 100);

foreach ($page->items as $dead) {
    logger()->warning("{$dead->endpointName}: {$dead->failureCode} after {$dead->attempts} attempts");
}

if ($page->items !== []) {
    Messaging::deadLetters()->replayOutbound(
        $tenant,
        array_map(fn ($dead) => $dead->deliveryId, $page->items),
        actor: 'user:42',
        reason: 'receiver fixed',
        spreadSeconds: 60,
    );
}
```

The same is available from the command line:

```bash
php artisan outbox:retry-dead-letters --event-type=order.placed --reason="receiver fixed" --dry-run
php artisan outbox:discard-dead-letters --failure-code=http_410 --reason="endpoint retired" --dry-run
```
