# Transport Contracts

## TransportDriver

```php
interface TransportDriver
{
    public function name(): string;                        // "http"
    /** Never throws for delivery outcomes. Throws TransportMisconfigured only for programming/config errors. */
    public function send(TransportRequest $request): TransportResult;
}
```

### TransportRequest (immutable)

| Field | Type | Notes |
|---|---|---|
| `url` | string | The endpoint's current URL |
| `pinnedAddresses` | `non-empty-list<string>` | IPs validated by the `DestinationGuard` (`SsrfGuard` from P7b). The transport **must** connect only to these. |
| `port` | int | Explicit (default 443 or 80) |
| `headers` | `array<string,string>` | Built by the pipeline (below) |
| `body` | string | Envelope bytes |
| `connectTimeoutSeconds`, `timeoutSeconds` | int | Effective values after lease clamping |
| `maxResponseBytes`, `excerptBytes` | int | |
| `allowInsecureHttp` | bool | true only if both the global and endpoint flags allow it |

### TransportResult

| Field | Type | Notes |
|---|---|---|
| `kind` | enum `response`, `connect_failed`, `timeout`, `tls_failed`, `dns_failed`, `blocked`, `protocol_error` | |
| `httpStatus` | ?int | for `response` |
| `retryAfterRaw` | ?string | The raw `Retry-After` header value |
| `responseExcerpt` | ?string | ≤ `excerptBytes`, UTF-8-sanitized, then redacted by the pipeline |
| `responseTruncated` | bool | The body exceeded `maxResponseBytes`. Reading stopped and the connection was closed. |
| `durationMs` | int | Monotonic |
| `errorDetail` | ?string | The curl error or message, redacted before storage |
| `failureCode` | ?FailureCode | The exact catalog reason, for a result without a status. When a driver leaves it out, the classifier picks one from `kind`. |

Classification into `FailureClass` and `FailureCode` happens in the pipeline (`ResponseClassifier`), not in the driver. Future transports therefore reuse the same taxonomy ([failure-handling](../reliability/failure-handling.md)).

## HTTP request specification (v1)

```
POST {path}?{query} HTTP/1.1
Host: {hostname}
Content-Type: application/json
User-Agent: {http.user_agent, default "LaravelReliableMessaging/1.x"}
webhook-id: {message_id}
webhook-timestamp: {unix seconds, taken from worker wall clock at signing}
webhook-signature: v1,{base64 sig current} [v1,{base64 sig previous}]
webhook-delivery-id: {delivery_id}
webhook-attempt: {attempt_number}
webhook-event-type: {event_type}
```

### Envelope (body)

```json
{
  "id": "0193b7c4-…-…",
  "type": "order.placed",
  "schema_version": 1,
  "occurred_at": "2026-12-11T09:15:02.123456Z",
  "aggregate": { "type": "order", "id": "42" },
  "correlation_id": "0193b7c4-…",
  "causation_id": null,
  "data": { "...": "the stored payload, inserted verbatim" }
}
```
- `data` is spliced in as the stored canonical JSON text. It is **not** decoded and re-encoded, so the bytes are identical to what was hashed at recording time.
- Key order is fixed as shown, and the envelope contains no per-attempt values. Retries therefore send byte-identical bodies.
- `tenant_id` is included only when `security.include_tenant_id_in_envelope = true` (default false), to avoid disclosing internal identifiers.

### Response handling

| Response | Treatment |
|---|---|
| 2xx | Delivered. The body is read up to the limit and the excerpt is stored. |
| 1xx as the final answer | Transient failure `http_1xx_unexpected` |
| Not valid HTTP, or the connection breaks first | Transient failure `connection_reset` |
| 3xx | Never followed (`allow_redirects = false`). Configuration failure `redirect_not_followed`. |
| 4xx/5xx | See [failure-handling](../reliability/failure-handling.md#failure-catalog) |
| Body > `max_response_bytes` | Reading stops and the connection is closed. **The status code still decides the outcome.** `responseTruncated = true`. |

## Guzzle implementation constraints (P5)

Guzzle 7 and 8 are both supported (OD-26). Their exceptions differ, so the curl error number and the timings are read from the transfer statistics, which both provide.

| Option | Value | Why |
|---|---|---|
| `allow_redirects` | `false` | SSRF (a redirect could point at an internal host) |
| `verify` | `true` (CA bundle from the system or `http.ca_bundle`). **Not configurable to false.** | TLS integrity |
| `proxy` | `http.proxy` or `''` | Explicit, so `HTTP_PROXY` environment variables are never picked up implicitly |
| `curl` → `CURLOPT_RESOLVE` | `["{host}:{port}:{ip1},{ip2}"]` | DNS pinning (ADR-018) |
| `protocols` (the driver also checks the scheme itself) | HTTPS only (HTTP if insecure is allowed) | Blocks `file://`, `gopher://` and similar |
| `handler` | The curl handler, always | Guzzle's stream handler ignores curl options, so pinning would silently not apply. **Do not set `stream`**: it switches to that handler. |
| `on_headers` | Keeps the response | The status is known even when the body is cut off |
| `sink` | A buffer that keeps the excerpt and ends the transfer at the limit | Response size limit, with bounded memory |
| `curl` → `CURLOPT_FRESH_CONNECT` / `CURLOPT_FORBID_REUSE` | `true` | No attempt reuses a connection opened for an earlier address check |
| `decode_content` | `false`, with `Accept-Encoding: identity` | A compressed body cannot expand past the limit |
| `expect`, `cookies` | `false` | One round trip, no state between requests |
| `http_errors` | `false` | Status handled by the classifier |
| `on_stats` | Captures the curl error number, the connection timing and the primary IP | Assert that the connection went to a pinned IP. A mismatch gives `blocked`/`ssrf_pin_mismatch`, a security failure. |

When an HTTP proxy is configured, `CURLOPT_RESOLVE` does not constrain the proxy's own resolution. In that case SSRF protection is the proxy's responsibility. `messaging:health` reports the WARNING `security.proxy`, and the docs say so.

## Future transports

A Kafka or SQS transport would implement `TransportDriver` and receive the same `TransportRequest` (with `url` reinterpreted as a URI such as `kafka://topic`). v1.0 does not ship or test any such transport. Introducing one requires its own ADR (ADR-020).
