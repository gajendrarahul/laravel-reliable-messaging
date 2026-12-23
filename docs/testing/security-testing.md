# Security Testing

| Area | Test | Method |
|---|---|---|
| SSRF ranges | `SsrfVectorsTest` | A table of more than 120 vectors (see [ssrf-protection](../security/ssrf-protection.md#verification-p7)) through `IpRangePolicy` and `UrlPolicy` |
| SSRF end-to-end | `SsrfIntegrationTest` | An endpoint URL whose hostname resolves (through `StaticDnsResolver`) to private addresses gives an attempt with `ssrf_blocked_ip` and **no TCP connection** (the receiver logs zero requests) |
| DNS rebinding | `DnsRebindingTest` | The resolver alternates answers. Assert the pin is used and `on_stats` matches. |
| Redirects | `NoRedirectTest` | 301/302/307/308 to loopback give `redirect_not_followed`, and the target receives nothing |
| TLS | `TlsVerificationTest` | Self-signed (no CA) gives `tls_certificate_invalid`. Wrong hostname gives the same. Expired gives the same. A valid certificate with the test CA succeeds. |
| Insecure scheme | `InsecureSchemeTest` | `http://` is rejected unless both flags are set |
| Signatures | `StandardWebhooksVectorsTest`, `SignerTest`, `VerifierTest` | Vectors and mutation of each signed component |
| Replay | `VerifierTest`, `InboxIngestTest`, `InboxDedupConcurrencyTest` | Boundary timestamps, duplicates |
| Secrets | `SecretAtRestTest` | The database column is ciphertext. Decryption works with `APP_PREVIOUS_KEYS` after APP_KEY rotation. |
| Secret leakage | `CanarySecretTest` | Canary secret plus failure paths. Grep logs, events, exceptions and rows: 0 hits. |
| Log injection | `RedactorTest`, `LogContextTest` | Control characters in error strings; payload fields are never written |
| Header injection | `UrlPolicyTest`, `EventTypeTest`, `EndpointDefinitionValidationTest`, `ConfigValidatorHttpTest` | A line break in a URL, an event type or the user agent is rejected at validation |
| Compression | `HeadersTest`, `ResponseLimitTest` | The request asks for `identity`, and raw bytes are capped. **Gap:** no test sends a compressed response |
| Size limits | `ResponseLimitTest`, `InboxIngestTest` | An endless response is cut off without using memory. An inbound request over the limit, or one that lies about its length, gives 413 before the database is touched. |
| Tenant isolation | The [tenant-isolation](../tenancy/tenant-isolation.md) suite | n/a |
| Constant-time | `ConstantTimeRuleTest` | Static scan |
| Operator safety | `BulkCommandScopeTest` | Exit 2 without a tenant scope |
| Dependencies | `composer audit` in CI | Fails on known advisories |

**Release gate:** the full security suite passes on both engines, `composer audit` is clean, and the [threat-model](../security/threat-model.md) has been reviewed for changes since the last release (P12 checklist).
