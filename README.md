# Laravel Reliable Messaging

A transactional outbox and inbox for Laravel. Record an event in the same database transaction as your business data, and workers deliver it as a signed webhook, with retries, dead letters and circuit breakers. On PostgreSQL and MySQL, with multi-tenancy.

> **Release candidate.** `v1.0.0-rc.1` is for trying the package out before 1.0.0. The version needs `@rc`, as shown below.

## Guarantees

- **Atomic recording.** A message exists if, and only if, your transaction commits.
- **At-least-once delivery. You will get duplicates.** A receiver must deduplicate on the `webhook-id` header.
- **No ordering.** A later event can arrive before an earlier one.
- **Effective-once inbox processing** of database writes made on the same connection. External side effects are not covered.

Exactly-once delivery over a network is not offered. See [delivery guarantees](docs/architecture/delivery-guarantees.md).

## Requirements

| | Supported |
|---|---|
| PHP | 8.3, 8.4, 8.5 |
| Laravel | 12, 13 |
| PostgreSQL | 15 or newer |
| MySQL | 8.4 LTS, 9.x |

MariaDB, SQLite and SQL Server are not supported. The [compatibility matrix](docs/release/compatibility-matrix.md) says what has actually been tested.

## Install

A new Laravel application uses SQLite, which does not work here: connect PostgreSQL or MySQL first.

```bash
composer require "gajendrarahul/laravel-reliable-messaging:^1.0@rc"
php artisan vendor:publish --tag=reliable-messaging-config
php artisan vendor:publish --tag=reliable-messaging-migrations
php artisan migrate
```

**New here? Follow [Getting started](docs/guides/getting-started.md).** It goes from a new application to a delivered webhook, step by step, with code to copy.

## Use

1. Write a class for your event, such as `OrderPlaced` ([example](docs/guides/getting-started.md#4-describe-an-event)).
2. Create an endpoint: the URL that receives it ([example](docs/guides/endpoints.md#manage-endpoints)).
3. Record the event in the same transaction as your data:

<!-- example: overview -->
```php
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;
use Illuminate\Support\Facades\DB;

Messaging::transaction(function () {
    DB::table('orders')->insert(['id' => 42]);

    Messaging::record(new OrderPlaced(orderId: 42, totalCents: 1999));
});
```

4. Run a worker. It signs and sends what you recorded, and retries when that fails:

```bash
php artisan outbox:work
```

In production, keep workers running with a supervisor and schedule the maintenance commands: [Operations](docs/guides/operations.md).

To receive webhooks in Laravel, use [the inbox](docs/guides/receiving-webhooks.md).

## Documentation

- [Getting started](docs/guides/getting-started.md), step by step, with troubleshooting
- [Recording messages](docs/guides/recording.md)
- [Endpoints and dead letters](docs/guides/endpoints.md)
- [Receiving LRM webhooks](docs/guides/verifying-signatures.md), for the other side, in any language
- [The inbox](docs/guides/receiving-webhooks.md)
- [Multi-tenancy](docs/guides/tenancy.md)
- [Operations](docs/guides/operations.md) and the [runbook](docs/release/operational-runbook.md)
- [Upgrading](docs/guides/upgrading.md)

The design documents start at [docs/README.md](docs/README.md). To report a vulnerability, see [SECURITY.md](SECURITY.md). To contribute, see [CONTRIBUTING.md](CONTRIBUTING.md).

## License

MIT. See [LICENSE](LICENSE).
