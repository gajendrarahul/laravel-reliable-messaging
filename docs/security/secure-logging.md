# Secure Logging

## What may and may not be logged

| Data | Logs | Events | Attempt rows | Exceptions |
|---|---|---|---|---|
| Ids (message, delivery, endpoint, inbox, correlation) | ✅ | ✅ | ✅ | ✅ |
| Tenant id | ✅ | ✅ | ✅ | ✅ |
| Event type, source, HTTP status, failure class and code, durations | ✅ | ✅ | ✅ | ✅ |
| Lease token | First 8 chars only | ❌ | ❌ | ❌ |
| Endpoint URL | Scheme + host + port only (path and query may contain tokens) | ❌ | ❌ | Host only |
| Payload / body | ❌ | ❌ | ❌ | ❌ |
| Response body | ❌ | ❌ | Redacted excerpt ≤ 2 KiB | ❌ |
| Secrets, signatures, `Authorization`, `Cookie`, `Set-Cookie`, `*-Token`, `*-Key` headers | ❌ | ❌ | ❌ | ❌ |
| curl or PHP error strings | Redacted | ❌ | Redacted, ≤ 1000 chars | Redacted |

## Redactor

`Domain\Security\Redactor::redact(string $text, int $maxBytes, array $secrets = [], array $signatures = [], bool $cut = false): string` applies, in order (`$cut` says the text was already cut off, so the start of a secret left at its end is removed too):
1. Exact-match replacement of every secret and signature it is given (current and previous endpoint secrets: the whole value, and the key as base64, unpadded and URL-safe base64, hex and raw bytes).
2. Replacement of control characters (prevents log forging) and of invalid UTF-8.
3. Regex replacement of `whsec_[A-Za-z0-9+/=]{20,}`, `v1,[A-Za-z0-9+/=]{40,}` (signature values), `Bearer\s+\S+`, `(?i)(api[_-]?key|token|secret|password)\s*[=:]\s*\S+`, and URL userinfo.
4. Truncation to the field limit with the marker `…[truncated]`.

Header allowlisting (inbox `store_headers`, response excerpt headers): only allowlisted headers are stored, and the sensitive ones listed above are always removed, even if allowlisted.

## Structured log format

Every LRM log call goes through `StructuredLogger` to the channel `observability.log_channel` (default: the app default). Messages are constant strings (`messaging.delivery.failed`) and the variables go in context (see [logging](../observability/logging.md)). This keeps log lines searchable and prevents injection through message interpolation.

## Verification

`RedactorTest` (each rule, including base64 and hex forms of secrets), `CanarySecretTest` (end-to-end), `InboundCanarySecretTest` (the same for the inbox), `LogContextTest` (nothing that could carry a payload or a secret is written). `RedactorTest` also covers log forging through control characters and an allowlist that names a sensitive header.
