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

`Redactor::redact(string $text, RedactionContext $ctx): string` applies, in order:
1. Exact-match replacement of every secret known in the context (current and previous endpoint secrets, decoded key bytes in base64 and hex) with `[redacted:secret]`.
2. Regex replacement of `whsec_[A-Za-z0-9+/=]{20,}`, `v1,[A-Za-z0-9+/=]{40,}` (signature values), `Bearer\s+\S+`, `(?i)(api[_-]?key|token|secret|password)\s*[=:]\s*\S+`, and URL userinfo.
3. Replacement of control characters (prevents log forging) and truncation to the field limit with the marker `…[truncated]`.

Header allowlisting (inbox `store_headers`, response excerpt headers): only allowlisted headers are stored, and the sensitive ones listed above are always removed, even if allowlisted.

## Structured log format

Every LRM log call goes through `StructuredLogger` to the channel `observability.log_channel` (default: the app default). Messages are constant strings (`messaging.delivery.failed`) and the variables go in context (see [logging](../observability/logging.md)). This keeps log lines searchable and prevents injection through message interpolation.

## Verification

`RedactorTest` (each rule, including base64 and hex forms of secrets), `CanarySecretTest` (end-to-end), `LogInjectionTest` (payload with `\n[CRITICAL] fake` never appears in logs), `HeaderAllowlistTest` (`Authorization` is stripped even when allowlisted).
