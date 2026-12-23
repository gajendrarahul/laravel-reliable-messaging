# Getting started

Follow this page from top to bottom. At the end, your Laravel application records an event, a worker sends it as a signed webhook, and the same application receives it, so you can see the whole path on one machine.

- **Sending webhooks** is the *outbox*. Steps 1 to 6 set it up.
- **Receiving webhooks** is the *inbox*. It is optional, and steps 7 and 8 use it to show the delivery arriving.

> Delivery is **at-least-once and unordered**. A receiver can get the same message twice and must deduplicate on the `webhook-id` header.

## Before you start

| You need | Check with |
|---|---|
| PHP 8.3 or newer with `curl`, `mbstring`, `openssl`, and `pdo_pgsql` or `pdo_mysql` | `php -m` |
| Laravel 12 or 13 | `php artisan --version` |
| **PostgreSQL 15+ or MySQL 8.4+** | your database server |
| `APP_KEY` set in `.env` (endpoint secrets are encrypted with it) | `php artisan key:generate` if empty |

**SQLite does not work.** A new Laravel application uses SQLite, so change that first. MariaDB and SQL Server do not work either.

## 1. Connect the database

In `.env`:

```ini
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=your_database
DB_USERNAME=your_user
DB_PASSWORD=your_password
```

For MySQL use `DB_CONNECTION=mysql` and `DB_PORT=3306`. If binary logging is on, MySQL needs `binlog_format=ROW`.

## 2. Install the package

The package is **not on Packagist yet**, so tell Composer where it is first:

```bash
composer config repositories.reliable-messaging vcs https://github.com/gajendrarahul/laravel-reliable-messaging
composer require gajendrarahul/laravel-reliable-messaging:dev-main
```

Then publish its configuration and migrations, and create the tables:

```bash
php artisan vendor:publish --tag=reliable-messaging-config
php artisan vendor:publish --tag=reliable-messaging-migrations
php artisan migrate
```

You now have `config/reliable-messaging.php` and eight new tables. The service provider is discovered automatically.

The tables must be in the **same database** as your business data. That is what makes a message commit or roll back together with it.

## 3. Allow sending to your own machine (local only)

By default webhooks go only to public `https` addresses on port 443. For this walkthrough, open `config/reliable-messaging.php`, find the `security` section and change three values:

| Key | Change to |
|---|---|
| `allow_insecure_http` | `true` |
| `allowed_ports` | `[443, 8000]` |
| `allowed_cidrs` | `['127.0.0.0/8']` |

**Undo this before you deploy** (step 9).

## 4. Describe an event

Create `app/Messaging/OrderPlaced.php`:

<!-- example: event -->
```php
<?php

namespace App\Messaging;

use Gajendrarahul\ReliableMessaging\Contracts\OutboxableEvent;
use Gajendrarahul\ReliableMessaging\Support\RecordsAsOutboxEvent;

final class OrderPlaced implements OutboxableEvent
{
    use RecordsAsOutboxEvent;

    public function __construct(private int $orderId, private int $totalCents) {}

    public function eventType(): string
    {
        return 'order.placed';
    }

    public function aggregateType(): string
    {
        return 'order';
    }

    public function aggregateId(): string
    {
        return (string) $this->orderId;
    }

    public function payload(): array
    {
        return ['id' => $this->orderId, 'total_cents' => $this->totalCents];
    }
}
```

## 5. Add two commands to try it with

Add this to the end of `routes/console.php`, after the code that is already there:

<!-- example: commands -->
```php
use App\Messaging\OrderPlaced;
use Gajendrarahul\ReliableMessaging\Domain\Endpoint\EndpointDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;

\Illuminate\Support\Facades\Artisan::command('demo:endpoint {url}', function (string $url) {
    $tenant = new TenantContext('default', config('database.default'));

    $endpoint = Messaging::endpoints()->create($tenant, new EndpointDefinition(
        name: 'demo',
        url: $url,
        eventTypes: ['order.*'],
        allowInsecureHttp: str_starts_with($url, 'http://'),
    ), actor: 'console');

    $this->line('SHOP_WEBHOOK_SECRET='.$endpoint->secret);
});

\Illuminate\Support\Facades\Artisan::command('demo:order {id}', function (string $id) {
    Messaging::transaction(function () use ($id) {
        // Save your own data here, in the same transaction.
        Messaging::record(new OrderPlaced((int) $id, totalCents: 1999));
    });

    $this->line('Recorded order '.$id);
});
```

## 6. Create the endpoint

An **endpoint** is a URL that receives the event types you list. Create it **before** recording: an endpoint added later does not get earlier messages.

```bash
php artisan demo:endpoint http://127.0.0.1:8000/webhooks/shop
```

It prints one line, `SHOP_WEBHOOK_SECRET=whsec_...`. **Copy that line into `.env`.** The secret is shown only this once; the receiver needs it to check signatures.

If you are sending to another system, give its URL instead, hand it the secret, and skip to step 8. Its developers need [Receiving LRM webhooks](verifying-signatures.md).

## 7. Receive it in the same application

Do this **after** the secret is in `.env`: the application refuses to start with a source whose secret is empty.

Create `app/Messaging/LogOrderPlaced.php`:

<!-- example: processor -->
```php
<?php

namespace App\Messaging;

use Gajendrarahul\ReliableMessaging\Contracts\InboxProcessor;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ProcessingContext;
use Illuminate\Support\Facades\Log;

final class LogOrderPlaced implements InboxProcessor
{
    public function process(InboxMessage $message, ProcessingContext $context): void
    {
        Log::info('Order received', $message->json()['data']);
    }
}
```

In `config/reliable-messaging.php`, **replace the whole `inbox` section** with this one. It is the default section with `sources` and `processors` filled in.

<!-- example: source-config -->
```php
// config/reliable-messaging.php
return [
    'inbox' => [
        'route' => [
            'enabled' => true,
            'prefix' => 'webhooks',
            'middleware' => ['api'],
            'tenant_parameter' => false,
        ],
        'max_body_bytes' => 1048576,
        'lease_seconds' => 300,
        'max_attempts' => 12,
        'unhandled_event_policy' => 'dead_letter',
        'mysql_lock_wait_timeout' => null,
        'sources' => [
            'shop' => [
                'verifier' => 'standard_webhooks_v1',
                'secrets' => [env('SHOP_WEBHOOK_SECRET')],
                'idempotency' => ['strategy' => 'header', 'header' => 'webhook-id'],
                'event_type' => ['from' => 'payload_path', 'path' => 'type'],
            ],
        ],
        'processors' => [
            'shop' => ['order.placed' => \App\Messaging\LogOrderPlaced::class],
        ],
    ],
];
```

The file has one `return [` at the top. Copy only the `'inbox' => [ ... ],` part into it.

This creates the route `POST /webhooks/shop`.

## 8. Send one

In the first terminal, start the application:

```bash
php artisan serve
```

In a second terminal:

```bash
php artisan demo:order 42
php artisan outbox:work --stop-when-empty
php artisan inbox:work --stop-when-empty
```

You should see, among any log lines:

| Command | Output ends with |
|---|---|
| `demo:order 42` | `Recorded order 42` |
| `outbox:work` | `Stopped (empty) after 1 deliveries: 1 delivered.` |
| `inbox:work` | `Stopped (empty) after 1 messages: 1 processed.` |

And `storage/logs/laravel.log` has an `Order received` line. That is the whole path: recorded, signed, sent, verified, processed.

Without `--stop-when-empty` the workers keep running and pick up new messages, which is how you run them for real.

## 9. Before you deploy

1. Put the `security` values from step 3 back: `false`, `[443]`, `[]`.
2. Remove the `demo:` commands, and the demo endpoint if you created it in a database you keep.
3. Run at least two workers under a process supervisor and schedule the maintenance commands: [Operations](operations.md).

## Use it in your own code

Record inside the same transaction as your data:

<!-- example: record -->
```php
use App\Messaging\OrderPlaced;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;
use Illuminate\Support\Facades\DB;

Messaging::transaction(function () {
    DB::table('orders')->insert(['id' => 42]);

    Messaging::record(new OrderPlaced(orderId: 42, totalCents: 1999));
});
```

Nothing is sent from your web request. The message is stored in your database, and a worker sends it afterwards.

## Test your code

<!-- example: fake -->
```php
use App\Messaging\OrderPlaced;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;

Messaging::fake();

// ... call the code under test ...
Messaging::record(new OrderPlaced(orderId: 7, totalCents: 500));

Messaging::assertRecorded(OrderPlaced::class, fn (OrderPlaced $event) => $event->aggregateId() === '7');
Messaging::assertRecordedTimes(OrderPlaced::class, 1);
```

More helpers are in [test utilities](../testing/test-utilities.md).

## Troubleshooting

Start with `php artisan outbox:status` (what is waiting or given up on) and `php artisan messaging:health` (what is wrong with the setup).

| You see | Cause and fix |
|---|---|
| `Unsupported database driver "sqlite"` | Step 1: use PostgreSQL or MySQL |
| `No transaction is open on connection "..."` | Call `record()` inside `Messaging::transaction()` or `DB::transaction()` |
| `Invalid configuration "reliable-messaging....": the key is missing` | A section was replaced with only some of its keys. Compare with the package's `config/reliable-messaging.php` |
| `...inbox.sources.shop.secrets": must be a list of non-empty strings` | `SHOP_WEBHOOK_SECRET` is empty where the application is starting, including build and CI servers |
| Nothing is delivered | No worker is running; or the endpoint was created after the message; or its event types do not match |
| Creating the endpoint is refused, or a delivery fails with `ssrf_blocked_ip`, `ssrf_blocked_port` or `insecure_scheme` | The URL is private, on another port or plain `http`. See step 3 and [internal receivers](endpoints.md#internal-and-local-receivers) |
| Delivery fails with `http_401` | The receiver has a different secret, or a server clock is wrong |
| Delivery fails with `http_404` | The URL path is wrong, or the inbox source is not configured |
| Delivery stays pending with `connection_refused` | The receiver is not running. It is retried automatically |
| `composer require` cannot find the package | The `composer config repositories...` line in step 2 was skipped |
| `composer require` names `guzzlehttp/guzzle` as the conflict | Your application is locked to a Guzzle older than 7.19.1 or 8.8.1. Add `-W` to the command so Composer may upgrade it |

After fixing the cause of a failed (dead-lettered) delivery, send it again:

```bash
php artisan outbox:retry-dead-letters --reason="fixed the URL"
```

## Next

- [Recording messages](recording.md): idempotency keys, correlation ids
- [Endpoints and dead letters](endpoints.md)
- [The inbox](receiving-webhooks.md)
- [Multi-tenancy](tenancy.md)
- [Operations](operations.md)
- [Compatibility matrix](../release/compatibility-matrix.md): what has been tested
