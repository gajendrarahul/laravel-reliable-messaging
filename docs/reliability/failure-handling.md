# Failure Handling

## Failure classes

| Class | Meaning | Retry? | Counts toward circuit? |
|---|---|---|---|
| `transient` | It might succeed later without anyone changing anything | Yes, until max attempts | Yes |
| `permanent` | The receiver rejected this request. Repeating the same bytes will not help. | No, dead-letter | No (the endpoint is up) |
| `security` | A security control blocked the attempt, or the receiver rejected authentication | No, dead-letter | No |
| `configuration` | LRM or endpoint configuration prevents delivery | No, dead-letter | No |

## Failure catalog

`failure_code` values are stable and part of the operator documentation.

| Code | Class | Trigger |
|---|---|---|
| `http_408`, `http_425`, `http_429`, `http_500`, `http_502`, `http_503`, `http_504` | transient | Status code |
| `http_5xx_other` | transient | Any other 5xx |
| `http_400`, `http_404`, `http_405`, `http_409`, `http_410`, `http_413`, `http_415`, `http_422` | permanent | Status code |
| `http_4xx_other` | permanent | Any other 4xx not listed |
| `http_401`, `http_403` | security | The receiver rejected the signature or identity |
| `redirect_not_followed` | configuration | 3xx |
| `http_1xx_unexpected` | transient | An informational final status (a protocol oddity) |
| `connect_timeout` | transient | Connection not established in time |
| `request_timeout` | transient | Total timeout exceeded |
| `connection_refused`, `connection_reset` | transient | TCP errors |
| `dns_temporary_failure` | transient | SERVFAIL or resolver timeout |
| `dns_nxdomain` | transient (with a warning log) | The hostname does not exist. Treated as transient so a DNS mistake is fixable within the retry horizon. |
| `tls_handshake_failed` | transient | Handshake error not caused by verification |
| `tls_certificate_invalid` | security | Certificate verification failed (expired, untrusted, hostname mismatch) |
| `ssrf_blocked_ip` | security | A resolved IP is in a blocked range |
| `ssrf_blocked_port` | security | Port not in `allowed_ports` |
| `ssrf_pin_mismatch` | security | The connected IP was not one of the pinned IPs |
| `insecure_scheme` | configuration | `http://` without permission |
| `invalid_url` | configuration | Unparseable URL, credentials in the URL, or a fragment |
| `secret_decrypt_failed` | configuration | `SecretCipher` failed (for example APP_KEY rotated without APP_PREVIOUS_KEYS) |
| `endpoint_archived` | n/a (cancellation, no attempt) | The endpoint was archived |
| `internal_error` | transient | Unexpected exception inside LRM's pipeline (a bug). Counted as an attempt. |
| `lease_expired` | transient | Recovery of a started attempt (`abandoned`) |
| `deferral_expired` | permanent | Held back for longer than `delivery.max_deferral_seconds` with no attempt (OD-04). No attempt row. |
| `processor_exception` | transient | Inbox processor threw a generic throwable |
| `processor_permanent` | permanent | `PermanentProcessingFailure` |
| `db_deadlock` | transient | Inbox T8 deadlock or serialization failure |
| `invalid_payload` | permanent | The stored inbox payload cannot be read |
| `transaction_leak` | configuration | An inbox processor left its transaction open, or closed it |
| `no_processor` | configuration | Inbox has no processor and the policy is `dead_letter` |

The enum `Domain\Transport\FailureCode` holds the codes a delivery attempt can end with. `internal_error`, `lease_expired`, `endpoint_archived`, `deferral_expired` and the inbox codes are set by the code that handles those cases and are not in it.

Classification overrides: `retry.status_overrides` (for example `['409' => 'transient']`) lets operators reclassify **status codes only**. Security and configuration codes cannot be overridden to transient, and `ConfigValidator` rejects an attempt to do so.

## Handling rules

1. **Classify once, in one place.** `ResponseClassifier` (outbound) and `ProcessorOutcomeClassifier` (inbound) are pure functions with exhaustive tests.
2. **Record before deciding.** Every failed attempt produces an attempt row in the same transaction as the status change. `deferral_expired` has none, because nothing was attempted.
3. **Dead-letter loudly.** `DeliveryDeadLettered` event, a WARNING log, and the metric `messaging_dead_letters_total{direction,failure_class}`.
4. **Never retry inside a worker loop.** A retry is always a new eligibility time in the database, so a crash between retries loses nothing.
5. **Errors in LRM itself** (bugs or unexpected exceptions in any pipeline stage) are caught per item. The pipeline then makes a best-effort *internal failure* write: if the attempt has not begun, it runs begin-attempt first (so the failure is counted and poison items stay bounded by `max_attempts`), then completes T4 as `transient_failure` with `failure_code = internal_error`. If that write also fails, the item stays `in_flight` and lease recovery handles it (`abandoned`, already counted). The worker logs ERROR with the exception class and continues. If more than `delivery.max_consecutive_internal_errors` (default 50) occur in a row, the worker exits 1 so the supervisor restarts it, which guards against a corrupted process state.
6. **Database errors in T4:** if T4 fails, for example because the connection was lost, the worker cannot know whether it committed. It reconnects and does nothing else for that item. If T4 committed, the state is correct. If not, lease recovery records an `abandoned` attempt, which can duplicate an actual delivery, in line with at-least-once.

## Verification

- `ResponseClassifierTest`: every row of the catalog, plus 100–599 sweeps to prove every status maps to exactly one class.
- `StatusOverrideValidationTest`: forbidden overrides are rejected at boot.
- `InternalErrorTest`: inject an exception in `LoadDeliveryContext` (before begin-attempt) and in `BuildRequest` (after it). Assert both are recorded as `internal_error` attempts, both end dead-lettered after `max_attempts`, and the worker keeps running.
