# Product Overview

## The problem: dual writes

A Laravel application that saves an order and then notifies another system makes two writes to two systems:

```php
DB::transaction(fn () => $order->save());
Http::post($partnerUrl, $order->toArray());   // or: event(new OrderPlaced) → queued job
```

Every ordering of these two writes can fail in a damaging way:
- Save first, then the process dies before the POST: the order exists and the partner never hears about it (**lost event**).
- POST first, then the save rolls back: the partner acts on an order that does not exist (**phantom event**).
- A queued job dispatched inside the transaction: with Redis queues the job can run before the commit, or be lost if Redis is flushed. `afterCommit` dispatch closes the first gap but not the second, because the job still lives outside the database.

Inbound webhooks have the mirror-image problem. If a controller processes the webhook synchronously and fails half-way, the sender retries, and the application either processes twice or loses the event when it returned 200 too early.

## The solution

LRM makes the message part of the business transaction and moves network I/O into reliable background workers:

```php
DB::transaction(function () use ($order) {
    $order->save();
    Messaging::record(new OrderPlaced($order));   // same connection, same transaction
});
// outbox:work workers deliver it — signed, retried, circuit-broken, dead-lettered if needed.
```

For inbound webhooks, LRM's controller verifies the signature, stores the request, and only then returns 202. An `InboxProcessor` applies the business effects in a transaction that also marks the message processed, so duplicates and crashes cannot double-apply them.

## Who it is for

| Audience | Need LRM meets |
|---|---|
| SaaS platforms sending webhooks to customers | Per-customer endpoints, signed payloads, retries, DLQ, protection against noisy or failing endpoints |
| Financial and transactional systems | No lost or phantom events, audit history of every attempt, operator replay with an audit trail |
| Multi-tenant Laravel applications | Tenant isolation in a shared database or a database per tenant |
| Teams without Kafka or RabbitMQ or Redis expertise | It works on the database they already run |
| Integrations receiving third-party webhooks | Verify, store, acknowledge, and process exactly once in the database |

## What makes it different

- **Correctness is specified and tested, not implied:** leases, conditional writes, append-only attempts, concurrency tests with real processes on real PostgreSQL and MySQL.
- **Honest guarantees:** at-least-once and unordered, with every duplicate source documented ([delivery-guarantees](../architecture/delivery-guarantees.md)).
- **Security by default:** HMAC signatures (compatible with Standard Webhooks), SSRF protection with DNS pinning, encrypted secrets with rotation, redacted logs.
- **Operable:** status, health, DLQ replay with audit, Prometheus-friendly metrics, lifecycle events.
