# Replay Protection

## Inbound

Two layers work together:

| Layer | Protects against | Mechanism | Window |
|---|---|---|---|
| Timestamp tolerance | Replays of old captured requests | `abs(now − webhook-timestamp) ≤ 300 s`, and the timestamp is covered by the signature | 300 s |
| Durable id dedup | Replays within the window, and legitimate sender retries | Unique `(tenant_id, source, idempotency_key)`. A duplicate gives 202 without reprocessing. | As long as the inbox row is retained (30 days by default) |

An attacker who captured a valid request can only resend it within 300 s, and the dedup layer absorbs that resend. The attacker cannot change the id or timestamp without invalidating the signature.

An event type taken from a header is not signed either. Use `payload_path` when the sender puts the type in the body.

**Tenants:** the signature does not cover the tenant, and dedup is per tenant. A secret that several tenants share would let a captured request be replayed to another tenant within the window, so the boot refuses it unless the source sets `secrets_shared_by_tenants` (I-102).

**Clock requirements:** the web servers that verify inbound requests need NTP-synchronized clocks. A skew of more than about 60 s reduces the effective window and may reject legitimate senders. `messaging:health` compares the PHP clock with the database clock and reports WARNING when the skew exceeds 30 s. This is a cheap proxy for NTP problems.

**Idempotency strategies:** the key must be covered by the signature, or a captured request could be sent again under a new key within the window. With the Standard Webhooks verifier the `header` strategy therefore accepts `webhook-id` only, checked at boot (I-101); a verifier of the host's own must see to it itself. With `payload_path`, the key must also be covered by the signature (it is, because it is part of the body). With `body_hash`, any byte change creates a new key, but the signature still blocks forgery.

## Outbound (helping receivers)

LRM gives receivers what they need for their own replay protection:
- `webhook-timestamp` is signed and fresh per attempt.
- `webhook-id` is stable across attempts and replays, so receivers deduplicate on it.
- `webhook-attempt` is informational only and not signed. Receivers must not base security decisions on it.

## Verification

`VerifierTest` (300 s accepted, 301 s rejected, past and future alike; a replay with a new timestamp fails), `ConfigValidatorInboxTest` (a key from an unsigned header is refused), `InboxIngestTest` and `InboxDedupConcurrencyTest` (the same signed request again gives one row and a 202), `HealthCheckUnitTest` (clock skew).
