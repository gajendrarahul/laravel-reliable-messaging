# Receiving LRM webhooks

This guide is for the application that **receives** the webhooks. It does not need this package or PHP.

## The request

```
POST /your/path
content-type: application/json
webhook-id: <message id, the same on every retry and replay>
webhook-timestamp: <unix seconds, when this attempt was signed>
webhook-signature: v1,<base64> [v1,<base64 with the previous secret>]
webhook-delivery-id, webhook-attempt, webhook-event-type
```

```json
{
  "id": "0193b7c4-7b2e-7c3a-9f10-1c2d3e4f5a6b",
  "type": "order.placed",
  "schema_version": 1,
  "occurred_at": "2026-12-11T09:15:02.123456Z",
  "aggregate": { "type": "order", "id": "42" },
  "correlation_id": "0193b7c4-7b2e-7c3a-9f10-000000000000",
  "causation_id": null,
  "data": { "id": 42, "total_cents": 1999 }
}
```

Ignore fields you do not know. Fields may be added.

## What you must do

1. **Verify the signature** over the raw bytes of the body. Do not parse and re-encode first.
2. **Reject old timestamps** (more than 300 seconds from now).
3. **Deduplicate on `webhook-id`.** You will sometimes receive a message twice.
4. **Do not rely on order.** A later event can arrive first.
5. **Answer 2xx quickly**, after you have stored the message. Do slow work afterwards.

The signature is `base64(HMAC-SHA256(key, "{webhook-id}.{webhook-timestamp}.{body}"))`, where `key` is the base64-decoded part of the secret after `whsec_`. Accept the request if **any** `v1,` entry matches. Compare in constant time. `webhook-attempt` and the other informational headers are not signed.

The format follows [Standard Webhooks](https://www.standardwebhooks.com/), so its libraries can be used too.

Header names below are lowercase. Lowercase them yourself if your framework does not.

## PHP

<!-- example: verify-php -->
```php
function verifyWebhook(string $secret, array $headers, string $body, ?int $now = null): bool
{
    $id = $headers['webhook-id'] ?? '';
    $timestamp = $headers['webhook-timestamp'] ?? '';

    if ($id === '' || ! ctype_digit($timestamp) || abs(($now ?? time()) - (int) $timestamp) > 300) {
        return false;
    }

    $key = base64_decode(substr($secret, strlen('whsec_')), true);
    $expected = 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));

    foreach (explode(' ', $headers['webhook-signature'] ?? '') as $candidate) {
        if (hash_equals($expected, $candidate)) {
            return true;
        }
    }

    return false;
}
```

## Python

`body` is `bytes`.

<!-- example: verify-python -->
```python
import base64
import hashlib
import hmac
import time


def verify_webhook(secret, headers, body, now=None):
    message_id = headers.get("webhook-id", "")
    timestamp = headers.get("webhook-timestamp", "")
    now = time.time() if now is None else now

    if not message_id or not timestamp.isdigit() or abs(now - int(timestamp)) > 300:
        return False

    key = base64.b64decode(secret[len("whsec_"):])
    content = f"{message_id}.{timestamp}.".encode() + body
    expected = "v1," + base64.b64encode(hmac.new(key, content, hashlib.sha256).digest()).decode()

    return any(
        hmac.compare_digest(expected, candidate)
        for candidate in headers.get("webhook-signature", "").split(" ")
    )
```

## JavaScript (Node.js)

`body` is a `Buffer` holding the raw request body.

<!-- example: verify-node -->
```js
const crypto = require('node:crypto');

function verifyWebhook(secret, headers, body, now = Math.floor(Date.now() / 1000)) {
  const id = headers['webhook-id'] || '';
  const timestamp = headers['webhook-timestamp'] || '';

  if (!id || !/^\d+$/.test(timestamp) || Math.abs(now - Number(timestamp)) > 300) {
    return false;
  }

  const key = Buffer.from(secret.slice('whsec_'.length), 'base64');
  const content = Buffer.concat([Buffer.from(`${id}.${timestamp}.`), body]);
  const expected = Buffer.from('v1,' + crypto.createHmac('sha256', key).update(content).digest('base64'));

  return (headers['webhook-signature'] || '').split(' ').some((candidate) => {
    const given = Buffer.from(candidate);

    return given.length === expected.length && crypto.timingSafeEqual(given, expected);
  });
}
```

If your receiver is a Laravel application, you can install this package there and use its [inbox](receiving-webhooks.md), which does all of this and processes each message once.
