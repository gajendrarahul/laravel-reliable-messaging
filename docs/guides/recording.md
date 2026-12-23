# Recording messages

## The rules

- `record()` must run inside an open database transaction on the connection that holds the package's tables. `Messaging::transaction()` picks the right one.
- If the transaction rolls back, the message is gone too.
- The payload may hold scalars, arrays, `null` and `JsonSerializable` objects. The default limit is 256 KiB (`outbox.max_payload_bytes`).
- Deliveries are planned for the endpoints that exist when you record.

## Idempotency keys

Return a stable key for the same fact and recording it twice stores it once. The same key with a different payload throws.

<!-- example: idempotent -->
```php
use Gajendrarahul\ReliableMessaging\Contracts\OutboxableEvent;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;
use Gajendrarahul\ReliableMessaging\Support\RecordsAsOutboxEvent;

final class InvoicePaid implements OutboxableEvent
{
    use RecordsAsOutboxEvent { idempotencyKey as private defaultKey; }

    public function __construct(private string $invoiceId) {}

    public function eventType(): string { return 'invoice.paid'; }

    public function aggregateType(): string { return 'invoice'; }

    public function aggregateId(): string { return $this->invoiceId; }

    public function payload(): array { return ['id' => $this->invoiceId]; }

    public function idempotencyKey(): ?string { return 'invoice.paid:'.$this->invoiceId; }
}

$first = Messaging::transaction(fn () => Messaging::record(new InvoicePaid('inv_1')));
$again = Messaging::transaction(fn () => Messaging::record(new InvoicePaid('inv_1')));
```

## Correlation and causation

Messages recorded inside `withContext()` share a correlation id. `RecordOptions` sets ids and private metadata for one call. Metadata is stored but never sent.

<!-- example: context -->
```php
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageContext;
use Gajendrarahul\ReliableMessaging\Domain\Message\RecordOptions;
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;

Messaging::withContext(new MessageContext('request-123'), function () {
    Messaging::transaction(fn () => Messaging::record(new InvoicePaid('inv_2')));
});

Messaging::transaction(fn () => Messaging::record(
    new InvoicePaid('inv_3'),
    (new RecordOptions)->withCorrelationId('import-7')->withMetadata(['source' => 'csv']),
));
```

For web requests, the `messaging.correlation` route middleware starts one correlation id per request.

## Versioning your payload

Increase `schemaVersion()` when you make a breaking change to a payload. Receivers see it as `schema_version` in the body.
