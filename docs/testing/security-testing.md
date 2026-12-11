# Security Testing

| Area | Test | Method |
|---|---|---|
| SSRF ranges | `SsrfVectorsTest` | A table of more than 120 vectors (see [ssrf-protection](../security/ssrf-protection.md#verification-p7)) through `IpRangePolicy` and `UrlPolicy` |
| SSRF end-to-end | `SsrfIntegrationTest` | An endpoint URL whose hostname resolves (through `StaticDnsResolver`) to private addresses gives an attempt with `ssrf_blocked_ip` and **no TCP connection** (the receiver logs zero requests) |
| DNS rebinding | `DnsRebindingTest` | The resolver alternates answers. Assert the pin is used and `on_stats` matches. |
| Redirects | `RedirectTest` | 301/302/307/308 to loopback give `redirect_not_followed`, and the target receives nothing |
| TLS | `TlsVerificationTest` | Self-signed (no CA) gives `tls_certificate_invalid`. Wrong hostname gives the same. Expired gives the same. A valid certificate with the test CA succeeds. |
| Insecure scheme | `InsecureSchemeTest` | `http://` is rejected unless both flags are set |
| Signatures | `StandardWebhooksVectorsTest`, `SignatureRoundTripTest`, `TamperedBodyTest`, `ForgedSignatureTest` | Vectors and mutation of each signed component |
| Replay | `ReplayWindowTest`, `ReplayDedupTest` | Boundary timestamps, duplicates |
| Secrets | `SecretAtRestTest` | The database column is ciphertext. Decryption works with `APP_PREVIOUS_KEYS` after APP_KEY rotation. |
| Secret leakage | `CanarySecretTest` | Canary secret plus failure paths. Grep logs, events, exceptions and rows: 0 hits. |
| Log injection | `LogInjectionTest` | CRLF payloads and error strings |
| Header injection | `HeaderInjectionTest` | CRLF in event type or URL is rejected at validation |
| Compression | `CompressionTest` | A gzip bomb response is read raw and capped |
| Size limits | `LargeResponseTest`, `InboxBodyLimitTest` | A 100 MB response is capped at 64 KiB. A 2 MiB inbound request gives 413 before any DB write (query count 0). |
| Tenant isolation | The [tenant-isolation](../tenancy/tenant-isolation.md) suite | n/a |
| Constant-time | `ConstantTimeRuleTest` | Static scan |
| Operator safety | `BulkCommandScopeTest` | Exit 2 without a tenant scope |
| Dependencies | `composer audit` in CI | Fails on known advisories |

**Release gate:** the full security suite passes on both engines, `composer audit` is clean, and the [threat-model](../security/threat-model.md) has been reviewed for changes since the last release (P12 checklist).
