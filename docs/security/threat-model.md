# Threat Model (STRIDE)

Assets: endpoint secrets, inbound secrets, payloads (may contain personal or financial data), the delivery integrity guarantee, tenant isolation, the internal network (SSRF target), worker availability.

| # | Threat | STRIDE | Vector | Mitigation | Residual risk | Test |
|---|---|---|---|---|---|---|
| T1 | Forged inbound webhook | Spoofing | An attacker POSTs to the inbox route | HMAC verification, no "none" verifier, constant-time compare | Secret leakage at the sender | `VerifierTest`, `InboxIngestTest` |
| T2 | Replay of a captured inbound request | Spoofing / Tampering | The attacker resends a valid request | ±300 s timestamp tolerance + durable dedup on a key that is signed (checked at boot for the built-in verifier) | Replay within 300 s of a *new* id is impossible without the secret (the id is signed). A host's own verifier must make sure its key is signed | `VerifierTest`, `InboxIngestTest`, `ConfigValidatorInboxTest` |
| T2a | Replay of a request to another tenant | Spoofing | A request signed for tenant A is sent to tenant B's URL | One secret per tenant. The boot refuses secrets from the configuration when several tenants can receive | `secrets_shared_by_tenants` accepts the risk. A host's own `InboundSecretProvider` that returns the same secret for two tenants is not detected | `InboundSecretProviderTest` |
| T3 | Body tampering | Tampering | MITM modifies the body | The signature covers id, timestamp and full body bytes. TLS. | none | `VerifierTest`, `SignerTest` |
| T4 | SSRF to internal services or cloud metadata | Elevation / Info disclosure | A tenant configures `https://169.254.169.254/` or `https://internal.corp` | IP-range blocklist after DNS resolution, pinning, port allowlist, no redirects | Operator allowlists (`allowed_cidrs`) reintroduce risk by design (the listed cloud metadata and platform addresses can never be allowed; a platform address that is not on the list can). A proxy (`http.proxy`) cannot be pinned: egress policy is then the deployment's job. A resolver that returns an address the platform reads differently is blocked, not guessed at. | `SsrfVectorsTest`, `IpRangePolicyTest`, `UrlPolicyTest`, `SsrfIntegrationTest` |
| T5 | DNS rebinding | Elevation | DNS answers public at save time and private at send time, or between check and connect | Resolution at send time, then the connection is pinned to the validated IP (`CURLOPT_RESOLVE`), and the connected IP is checked with `on_stats` | none known | `DnsRebindingTest`, `PinnedConnectionTest` |
| T6 | Redirect to an internal host | Elevation | The endpoint returns `302 Location: http://10.0.0.1` | Redirects are never followed | none | `NoRedirectTest` |
| T7 | Secret disclosure from the database | Info disclosure | A DB dump or backup leak | Secrets encrypted with APP_KEY (stored separately from the DB) | APP_KEY compromise as well. Mitigated by rotation. | `SecretAtRestTest` |
| T8 | Secret disclosure in logs or errors | Info disclosure | Exception messages, debug logs, attempt rows | Redactor applied to all outbound text. Events have no secrets. Exceptions carry ids only. | Host listeners that log raw data. A secret echoed back in pieces that are not its whole value, its key in base64 or hex, or the key bytes is not recognized. A debug stack trace can show a string argument (PHP shortens each to 15 characters; LRM passes secrets as `SigningSecret` objects, which print as `Object(...)`). Set `zend.exception_ignore_args=On` in production. | `CanarySecretTest`, `RedactorTest` |
| T9 | Cross-tenant data access | Info disclosure | A bug passes a foreign id, or the tenant is spoofed in an inbound body | Tenant predicates on every query, tenant from routing only, isolation suite | Host resolver bugs | Isolation suite |
| T10 | Cross-tenant signing | Spoofing | A delivery signed with another tenant's secret | The endpoint is loaded by `(id, tenant_id)` of the delivery | none | `SharedTenancyWorkerTest` (each tenant's own secret; an endpoint of another tenant is never used), `EndpointRepositoryTest` |
| T11 | Resource exhaustion by large responses | DoS | The endpoint streams gigabytes | Streamed read capped at 64 KiB, timeouts | none | `ResponseLimitTest` |
| T12 | Resource exhaustion by slow endpoints | DoS | The endpoint holds connections open | Total and connect timeouts, circuit breaker | Workers occupied for up to `timeout` | `TimeoutTest` (slow answer, stalled body) |
| T13 | Inbox flood | DoS | High-rate POSTs with invalid signatures | Cheap rejection before any DB write, plus host rate limiting middleware | Verification CPU cost (HMAC is cheap) | Not load tested (B9 has no harness) |
| T14 | Inbox storage flood with valid signatures | DoS | A compromised sender secret | Dedup, body size limit, alerting on ingest rate | Requires the sender's secret | n/a |
| T15 | Payload injection into logs | Tampering | Payload contains log-forging newlines | Payloads are never logged. Excerpts are stored, not logged. Structured logging (JSON) escapes. | none | `RedactorTest`, `LogContextTest` |
| T16 | Lease token guessing to hijack completion | Tampering | Requires DB write access anyway | UUIDv4 tokens, conditional writes | n/a (needs DB access) | n/a |
| T17 | Operator mistake (mass replay or discard across tenants) | Repudiation / Tampering | CLI misuse | `--tenant`/`--all-tenants` required, confirmation, dry-run, audit log with actor and reason | Shell access is trusted | `BulkCommandScopeTest` |
| T18 | Downgrade to HTTP | Info disclosure | A tenant configures `http://` | Rejected unless two flags are set. Health warns. | Explicit operator opt-in | `InsecureSchemeTest` |
| T19 | TLS MITM | Spoofing / Info disclosure | Invalid certificate | `verify = true` always, hostname verification preserved with pinning | Compromised CAs | `TlsVerificationTest` |
| T20 | Timing attack on signature comparison | Info disclosure | Measuring response times | `hash_equals` | none | `ConstantTimeRuleTest` |
| T21 | Header injection via endpoint URL or event type | Tampering | CRLF in values | URL parsed and validated. Event type regex. Guzzle rejects CRLF in headers. | none | `UrlPolicyTest`, `EventTypeTest`, `EndpointDefinitionValidationTest`, `ConfigValidatorHttpTest` |
| T22 | Decompression bomb | DoS | `Content-Encoding: gzip` response | `Accept-Encoding: identity`. Guzzle `decode_content = false`. Raw bytes capped. | none | `HeadersTest` (asks for `identity`), `ResponseLimitTest` (the cap; a compressed body is not unpacked) |

## Reviewed in P7 (2026-12-12)

The controls above were built and tested as listed. What the review changed:

- **T4:** the address policy unwraps IPv4-mapped, NAT64 and 6to4 addresses and judges the IPv4 address inside, for blocking and for allowing. `localhost` names are refused without DNS. Resolver answers that are not canonical addresses are blocked.
- **T8:** the redactor also removes the key bytes and the URL-safe base64 form of a secret. `CanarySecretTest` found the key bytes in a stored response excerpt before this was added.
- **New residual risk:** the Standard Webhooks specification publishes no fixed secret and signature pair (see `tests/Fixtures/standard-webhooks-vectors.json`), so interoperability is shown with inputs from the specification and its reference tests and with signatures computed independently from its formula. The reference library was not run in P7; it was in P12 (below).
- **New residual risk:** without the `intl` extension, hosts with non-ASCII names are refused. `dns_get_record` may not return AAAA records on some platforms, in which case only IPv4 addresses are checked and pinned; `DnsResolver` is the seam to replace.

## Reviewed in P12 (2026-12-23)

- **T4 (I-100):** more address forms that lead to internal hosts are blocked, and cloud platform addresses stay blocked inside an allowed range.
- **T2 (I-101):** with the Standard Webhooks verifier, the idempotency key comes from `webhook-id` or the signed body, never from another header.
- **T2a (I-102), new threat:** a secret shared by several tenants let a request be replayed from one to another. The boot refuses it.
- **T10, T22:** each now has a test of its own.
- **Signatures:** compared by hand with the Standard Webhooks reference libraries, see [hmac-signatures](hmac-signatures.md). This check is not part of the test suite.
- **Remaining risks:** an event type taken from a header is not signed. A host's own verifier or secret provider can bring T2 and T2a back. A platform address that is not on the list can be opened by a wide allowed range.

## Out of scope for the threat model

A compromised host application or APP_KEY, a compromised database administrator, and sender-side secret management.
