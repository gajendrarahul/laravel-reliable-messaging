# Multi-tenancy

The package works with your tenancy. It does not manage tenants.

| `tenancy.mode` | Tables live in | You provide |
|---|---|---|
| `single` (default) | your database | nothing |
| `shared` | one database for all tenants | `TenantContextResolver` |
| `separate` | each tenant's database | `TenantContextResolver`, `TenantConnectionResolver`, `TenantDatabaseManager` |

Tables in a central database with business data in tenant databases is not supported: the two cannot commit together.

## Shared database

This example takes the tenant from the signed-in user, and from the route for inbound webhooks. `forInboundRequest()` must use routing data only, never the body.

<!-- example: shared-resolver -->
```php
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\TenantContextMissing;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

final class UserTenantResolver implements TenantContextResolver
{
    public function current(): TenantContext
    {
        $tenant = auth()->user()?->tenant_id ?? throw new TenantContextMissing('No tenant is signed in.');

        return new TenantContext((string) $tenant, config('database.default'));
    }

    public function forInboundRequest(InboundRequest $request, SourceDefinition $source): ?TenantContext
    {
        $tenant = $request->routeParameters['tenant'] ?? null;

        // Look the id up in your tenants table; null answers 404.
        return in_array($tenant, config('tenants.ids', []), true)
            ? new TenantContext($tenant, config('database.default'))
            : null;
    }
}
```

In `config/reliable-messaging.php`, **replace the whole `tenancy` section** with this one. Every key is listed, so nothing goes missing.

<!-- example: shared-config -->
```php
// config/reliable-messaging.php
return [
    'tenancy' => [
        'mode' => 'shared',
        'resolvers' => [
            'context' => UserTenantResolver::class,
            'connection' => null,
            'manager' => null,
        ],
        'purge_on_deactivate' => true,
        'max_open_tenant_connections' => 10,
        'failed_tenant_backoff_seconds' => 60,
        'business_connection_per_tenant' => false,
    ],
];
```

For inbound webhooks at `/webhooks/{tenant}/{source}`, also set `inbox.route.tenant_parameter` to `true`, and give each tenant [its own secret](receiving-webhooks.md#one-secret-per-tenant).

In a queued job or command there is no signed-in user. Pass the tenant: `(new RecordOptions)->forTenant($tenant)`.

## A database per tenant

Publish the migrations into your tenant migration path, so every tenant database gets the tables. If you use a tenancy package, call its own initialise and end functions in `activate()` and `deactivate()`.

<!-- example: separate-resolver -->
```php
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantConnectionResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantContextResolver;
use Gajendrarahul\ReliableMessaging\Contracts\Tenancy\TenantDatabaseManager;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\TenantContextMissing;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** One "tenant" connection, pointed at the database of whichever tenant is active. */
final class DatabasePerTenant implements TenantConnectionResolver, TenantContextResolver, TenantDatabaseManager
{
    public function current(): TenantContext
    {
        $tenant = config('tenants.current') ?? throw new TenantContextMissing('No tenant is active.');

        return new TenantContext($tenant, 'tenant');
    }

    public function forInboundRequest(InboundRequest $request, SourceDefinition $source): ?TenantContext
    {
        $tenant = $request->routeParameters['tenant'] ?? null;

        return in_array($tenant, config('tenants.ids', []), true) ? new TenantContext($tenant, 'tenant') : null;
    }

    public function connectionFor(string $tenantId): string
    {
        return 'tenant';
    }

    /** Only tenants whose database has been migrated. */
    public function tenants(): iterable
    {
        return config('tenants.ids', []);
    }

    public function activate(TenantContext $tenant): void
    {
        config()->set('database.connections.tenant.database', $this->expectedDatabaseName($tenant));
        config()->set('tenants.current', $tenant->tenantId);
        DB::purge('tenant');
    }

    public function deactivate(TenantContext $tenant): void
    {
        config()->set('tenants.current', null);
    }

    public function migrate(TenantContext $tenant): void
    {
        $this->activate($tenant);
        Artisan::call('migrate', ['--database' => 'tenant', '--path' => 'database/migrations/tenant', '--force' => true]);
    }

    public function expectedDatabaseName(TenantContext $tenant): ?string
    {
        return config('tenants.database_prefix', 'tenant_').$tenant->tenantId;
    }
}
```

In `config/reliable-messaging.php`, **replace the whole `tenancy` section** with this one. Every key is listed, so nothing goes missing.

<!-- example: separate-config -->
```php
// config/reliable-messaging.php
return [
    'tenancy' => [
        'mode' => 'separate',
        'resolvers' => [
            'context' => DatabasePerTenant::class,
            'connection' => DatabasePerTenant::class,
            'manager' => DatabasePerTenant::class,
        ],
        'purge_on_deactivate' => true,
        'max_open_tenant_connections' => 10,
        'failed_tenant_backoff_seconds' => 60,
        'business_connection_per_tenant' => false,
    ],
];
```

Before each tenant's work the package checks that the connection points at `expectedDatabaseName()`.

## Commands in a multi-tenant application

Maintenance commands that change data need a tenant choice:

```bash
php artisan outbox:recover-expired --all-tenants
php artisan outbox:prune --all-tenants
php artisan outbox:status --tenant=acme
php artisan outbox:work --tenant-shard=1/4
```
