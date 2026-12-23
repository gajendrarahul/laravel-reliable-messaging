# The inbox

The inbox receives signed webhooks, stores each one once, answers `202` after the commit, and runs your processor inside a transaction.

Your database writes and the "processed" mark commit together. Effects outside that database (HTTP calls, email) are not covered: record them with `Messaging::record()` inside the processor.

## 1. Write a processor

<!-- example: processor -->
```php
use Gajendrarahul\ReliableMessaging\Contracts\InboxProcessor;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboxMessage;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\ProcessingContext;
use Illuminate\Support\Facades\DB;

final class OrderPlacedProcessor implements InboxProcessor
{
    public function process(InboxMessage $message, ProcessingContext $context): void
    {
        $data = $message->json()['data'];

        DB::connection($context->connectionName())->table('orders')->insert(['id' => $data['id']]);
    }
}
```

Return to mark it processed. Throw `PermanentProcessingFailure` to dead-letter it now. Throw anything else to retry it. Do not commit or roll back yourself.

## 2. Configure the source

In `config/reliable-messaging.php`, **replace the whole `inbox` section** with this one. Every key is listed, so nothing goes missing.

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
                'secrets' => [env('SHOP_WEBHOOK_SECRET')], // list two while rotating
                'idempotency' => ['strategy' => 'header', 'header' => 'webhook-id'],
                'event_type' => ['from' => 'payload_path', 'path' => 'type'],
            ],
        ],
        'processors' => [
            'shop' => ['order.placed' => OrderPlacedProcessor::class],
        ],
    ],
];
```

The sender now posts to `POST /webhooks/shop`. An event with no processor is dead-lettered unless `unhandled_event_policy` is `skip`.

**Set the secret everywhere the application boots.** With an empty secret the application refuses to start, and that includes `composer install` and `php artisan` on a build or CI server. Sources are checked at boot so that a mistake stops a deployment instead of refusing webhooks later.

Do not add session, CSRF or authentication middleware to the route. The signature is the authentication. Rate limiting is fine.

## 3. Run the worker

```bash
php artisan inbox:work
php artisan inbox:retry-dead-letters --source=shop --reason="bug fixed" --dry-run
php artisan inbox:prune
```

Keep `retention.inbox_processed_days` longer than the sender keeps retrying: after pruning, a re-sent message is processed again.

## Test it

<!-- example: inbox-test -->
```php
use Gajendrarahul\ReliableMessaging\Testing\InboxRequestFactory;

$request = InboxRequestFactory::standardWebhooks(config('reliable-messaging.inbox.sources.shop.secrets.0'))
    ->request('{"type":"order.placed","data":{"id":9}}');

// In a feature test, send $request->body with $request->headers to /webhooks/shop.
```

## A sender with its own signature scheme

Implement `InboundSignatureVerifier` and name the class as the source's `verifier`. This example is for a sender that puts a hex HMAC of the body in `x-signature`.

<!-- example: verifier -->
```php
use Gajendrarahul\ReliableMessaging\Contracts\InboundSignatureVerifier;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\InboundRequest;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\RejectionReason;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\VerificationResult;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecrets;

final class HexHmacVerifier implements InboundSignatureVerifier
{
    public function verify(InboundRequest $request, SourceDefinition $source, InboundSecrets $secrets): VerificationResult
    {
        $given = $request->headers['x-signature'] ?? '';

        if ($given === '') {
            return VerificationResult::rejected(RejectionReason::MissingHeaders);
        }

        foreach ($secrets->all() as $secret) {
            if (hash_equals(hash_hmac('sha256', $request->body, $secret->reveal()), $given)) {
                return VerificationResult::verified();
            }
        }

        return VerificationResult::rejected(RejectionReason::BadSignature);
    }

    public function method(): string
    {
        return 'hex_hmac_sha256';
    }
}
```

A scheme without a signed timestamp has no replay window: only the idempotency key stops a captured request from being processed again after pruning. Take the key from something the sender signs: with an unsigned header, a captured request can be sent again under a new key and is processed again. For this example that means the `payload_path` idempotency strategy.

## One secret per tenant

With several tenants, each needs its own secret: the signature does not say which tenant a webhook is for, so with a shared one a captured request could be replayed to another tenant. The application does not start when tenants would share the secrets of the configuration. If your sender has only one secret, set `'secrets_shared_by_tenants' => true` on the source, and check in the processor that the message belongs to the tenant.

Bind `InboundSecretProvider` in a service provider to load secrets from your own storage:

<!-- example: secret-provider -->
```php
use Gajendrarahul\ReliableMessaging\Contracts\InboundSecretProvider;
use Gajendrarahul\ReliableMessaging\Domain\Inbox\SourceDefinition;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecret;
use Gajendrarahul\ReliableMessaging\Domain\Security\InboundSecrets;
use Gajendrarahul\ReliableMessaging\Domain\Tenancy\TenantContext;

final class ConfigPerTenantSecrets implements InboundSecretProvider
{
    public function secretsFor(SourceDefinition $source, TenantContext $tenant): InboundSecrets
    {
        $secret = config("webhooks.{$tenant->tenantId}.{$source->name}");

        return $secret === null ? new InboundSecrets : new InboundSecrets(new InboundSecret($secret));
    }
}

app()->bind(InboundSecretProvider::class, ConfigPerTenantSecrets::class);
```
