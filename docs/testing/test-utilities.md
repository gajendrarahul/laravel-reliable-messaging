# Test utilities (public API)

Four classes help you test your own code against LRM. They are public API: names and documented behavior follow semver. Everything else under `Testing\` is for LRM's own tests.

| Class | For |
|---|---|
| `Messaging::fake()` / `Testing\MessagingFake` | Code that records messages: assert what was recorded, without a database |
| `Testing\FakeTransport` | The delivery worker: script what endpoints answer, see what was sent |
| `Testing\InboxRequestFactory` | Inbox processors and routes: requests signed the way a sender signs them |
| `Testing\FrozenClock` | Code that takes a `Clock` |

`MessagingFakeTest`, `InboxRequestFactoryTest` and `PublicTestingExamplesTest` run the examples below, and the last one also parses every code block on this page.

## Messaging::fake()

```php
use Gajendrarahul\ReliableMessaging\Laravel\Facades\Messaging;

public function test_placing_an_order_records_a_message(): void
{
    Messaging::fake();

    $this->post('/orders', ['total' => 10])->assertCreated();

    Messaging::assertRecorded(OrderPlaced::class, fn (OrderPlaced $event) => $event->aggregateId() === '42');
    Messaging::assertNotRecorded('invoice.paid');
    Messaging::assertRecordedTimes('order.placed', 1);
}
```

`fake()` puts an in-memory `OutboxRecorder` in the container, so `Messaging::record()` and code that injects `OutboxRecorder` are both covered. It needs no database and no open transaction. Like the real recorder it deduplicates by idempotency key (per tenant) and throws `IdempotencyConflict` when the key is reused with another payload.

The first argument of an assertion is an event class, an interface, or an event type such as `order.placed`. The callback receives the event and the `RecordOptions` (or `null`) and returns `true` to match. Calling an assertion before `fake()` throws a `LogicException` that says so. `Messaging::fake()` returns the `MessagingFake`, which also has `recorded()`.

## FakeTransport

```php
use Gajendrarahul\ReliableMessaging\Contracts\TransportDriver;
use Gajendrarahul\ReliableMessaging\Domain\Transport\TransportResult;
use Gajendrarahul\ReliableMessaging\Testing\FakeTransport;

$transport = new FakeTransport;
$this->app->instance(TransportDriver::class, $transport);

$transport->willReturn(TransportResult::response(503), TransportResult::response(200));
$transport->using(fn ($request) => null); // null falls back to the queued results, then to 200

// ... run the worker ...

$this->assertCount(2, $transport->requests());
```

It answers 200 unless told otherwise and keeps every request it was given.

## InboxRequestFactory

```php
use Gajendrarahul\ReliableMessaging\Testing\InboxRequestFactory;

$factory = InboxRequestFactory::standardWebhooks('whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=');
$request = $factory->request('{"type":"invoice.paid"}', id: 'msg_42');

$this->call('POST', '/webhooks/stripe', [], [], [], $this->transformHeadersToServerVars($request->headers), $request->body)
    ->assertSuccessful();

$tampered = $request->withBody('{"type":"invoice.refunded"}');   // the signature no longer matches
$unsigned = $request->with('webhook-signature', null);           // header taken away
```

The secret is one of the source's `secrets`. A request it makes verifies against the real verifier, and fails for another secret, a changed body, a timestamp outside the tolerance (`request($body, timestamp: time() - 86400)`) or a removed header.

## FrozenClock

```php
use Gajendrarahul\ReliableMessaging\Domain\Shared\Clock;
use Gajendrarahul\ReliableMessaging\Testing\FrozenClock;

$clock = new FrozenClock;
$this->app->instance(Clock::class, $clock);

$clock->advance(120);
```

It stands still until `advance()`. **It does not move the database's time.** To make a lease expire or a retry due in a test, update the row (`lease_expires_at`, `available_at`) into the past, as LRM's own tests do ([testing-strategy](testing-strategy.md), rule 3).
