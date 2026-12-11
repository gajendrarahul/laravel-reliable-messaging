# Secret Management

## Endpoint (outbound) secrets

| Aspect | Design |
|---|---|
| Generation | `SecretGenerator`: `whsec_` + base64(`random_bytes(32)`). Hosts may supply their own (validated: decodes to 24–64 bytes). |
| Storage | `webhook_endpoints.secret_encrypted` = `SecretCipher::encrypt(secret)`. The default `LaravelSecretCipher` uses `Illuminate\Contracts\Encryption\Encrypter` (AES-256-CBC with HMAC, or AES-256-GCM, according to the app's `cipher` config). |
| Disclosure | Plaintext is returned **once**, from `create()` and `rotateSecret()`. It is never returned by `find()` or `list()`, never in events, never in logs. |
| Use | Decrypted per attempt, used, and discarded (see hmac-signatures). |
| APP_KEY rotation | Laravel's `APP_PREVIOUS_KEYS` lets old ciphertexts decrypt after APP_KEY changes (technology fact V11). Re-encrypting to the new key: the `messaging:reencrypt-secrets` maintenance path is **out of scope for v1.0**. Operators keep the old key in `APP_PREVIOUS_KEYS` until rows are naturally re-encrypted by rotation. This is documented in the runbook. |
| Decryption failure | Configuration failure `secret_decrypt_failed`. The delivery dead-letters. `messaging:health` samples endpoints and reports CRITICAL on failure. |

## Rotation

```
rotateSecret(tenant, endpoint, actor, overlapSeconds = 86400, newSecret = null)
  BEGIN
    SELECT … FOR UPDATE (endpoint)
    previous_secret_encrypted  = secret_encrypted
    previous_secret_expires_at = db_now() + overlapSeconds
    secret_encrypted           = encrypt(new)
    secret_version            += 1
    config_version            += 1
    INSERT audit (endpoint.secret_rotated, actor)   -- no secret material in context
  COMMIT
  return RotatedSecret(plaintext new, version, previousExpiresAt)
```
- During the overlap, every delivery carries two signatures (current and previous). The receiver can switch secrets at any time within the overlap.
- Rotating again during an overlap replaces the previous secret. Only one previous secret is kept. This is documented as a deliberate limit.
- `overlapSeconds = 0` gives an immediate cutover (one signature).
- Attempt rows store `secret_version` for forensics.

## Inbound (source) secrets

- Configured per source (`inbox.sources.*.secrets`, from env), or supplied by a host-bound `InboundSecretProvider` for per-tenant secrets (the host stores them, ideally encrypted with `SecretCipher`).
- Rotation means listing both old and new secrets during the sender's rotation window. The verifier tries all of them.

## Handling rules (enforced by review checklist and tests)

1. `SigningSecret` / `InboundSecret` value objects redact on `__toString`, `__debugInfo`, `jsonSerialize`, `var_export` and `__serialize` (throws, so they cannot be serialized into queues).
2. No secret is placed in exception messages, log context, event payloads, attempt rows or audit context.
3. Secrets are never placed in URLs.
4. The `CanarySecretTest` uses a unique canary secret, runs the full outbound and inbound flows including failures, and greps every log line, event, exception and database row (except the encrypted column) for the canary and its base64 forms. It requires zero hits.
