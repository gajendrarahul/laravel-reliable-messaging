# P7: Security Architecture

## 1. Objective
Deliver the complete security architecture: verified-interoperable signatures, inbound verification, complete SSRF protection with DNS pinning, secret rotation with dual signatures, and systematic redaction. Prove each control with adversarial tests.

## 2. Scope
**P7a (pure, can start after P1):** `IpRangePolicy`, `UrlPolicy`, `Redactor` (full rules), `StandardWebhooksVerifier`, `HmacSha256Signer` vectors (if the P5 signer exists, add vectors; otherwise create the signer), `SigningSecret`/`InboundSecret` value objects, `ConstantTimeRuleTest`.
**P7b (after P5):** `SsrfGuard` (replaces `BasicDestinationGuard`), `SystemDnsResolver` + `StaticDnsResolver`, the pin-mismatch check, allow and block CIDR configuration with metadata protection, port policy, insecure-HTTP dual flags, rotation (`rotateSecret` with overlap, dual signatures, `secret_version` on attempts), `InboundSecretProvider` + config provider, the `CanarySecretTest`, TLS tests, the health checks for security configuration (implemented in P10 but specified here).

## 3. Explicit non-scope
The inbox controller (P8 uses the verifier); mTLS; APP_KEY re-encryption command (out of v1).

## 4. Prerequisites
P7a: P1. P7b: P5 and P7a.

## 5. Architectural decisions applied
ADR-010, ADR-018, ADR-019 (I8), technology decision D9.

## 6. Required components
As in Scope.

## 7. Required contracts
`InboundSignatureVerifier`, `SignatureSigner`, `DnsResolver`, `SecretCipher`, `InboundSecretProvider`.

## 8. Database changes
None (the rotation columns exist since P1).

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `src/Domain/Security/{IpRangePolicy,UrlPolicy,RedactionRules}.php` | Pure policies |
| `src/Infrastructure/Security/{SsrfGuard,SystemDnsResolver,StandardWebhooksVerifier,Redactor}.php` | Integration |
| `tests/Security/*` | Adversarial suites |
| `tests/Fixtures/standard-webhooks-vectors.json` | Copied from the specification with its source URL and retrieval date |

## 10. Implementation tasks
1. Fetch the Standard Webhooks specification and test vectors. Record the URL and commit in the fixture header. Implement and pass them. **If the vectors contradict [hmac-signatures](../security/hmac-signatures.md), stop and update the doc through the consistency review.**
2. IP policy with binary CIDR matching, IPv6 embedded-IPv4 unwrapping, and an allowlist with metadata protection.
3. URL policy (userinfo, fragment, IDNA, numeric IPv4 forms).
4. SsrfGuard in the pipeline (steps 1–7 of [ssrf-protection](../security/ssrf-protection.md)). Delete `BasicDestinationGuard`.
5. Rotation with dual signatures. Save-time validation through the same policies.
6. Redactor wired into the excerpt, error messages, logs and exceptions.
7. The canary test across outbound and (once P8 exists, extended there) inbound.

## 11. Unit tests
`IpRangePolicyTest`, `UrlPolicyTest`, `RedactorTest`, `VerifierTest`, `StandardWebhooksVectorsTest`, `SecretValueObjectRedactionTest`, `AllowlistValidationTest`.

## 12. Integration tests
`SsrfIntegrationTest`, `DnsRebindingTest`, `RedirectTest`, `TlsVerificationTest` (expanded), `RotationDualSignatureTest`, `SecretAtRestTest` (with APP_PREVIOUS_KEYS), `CanarySecretTest`, `InsecureSchemeTest`, `ProxyDelegationWarningTest`.

## 13. Failure tests
A DNS resolver timeout gives transient `dns_temporary_failure`. An undecryptable secret gives configuration and dead-letters. A pin mismatch (simulated by a test transport returning a different primary IP) gives security.

## 14. Security considerations
This phase *is* the security architecture. Also re-review the [threat-model](../security/threat-model.md) and update residual risks.

## 15. Dependencies on other phases
P7a: P1. P7b: P5. It blocks P8 (verifier) and the release.

## 16. Deliverables
The complete security controls and suites. The interim guard is removed.

## 17. Acceptance criteria
- The vectors pass. All SSRF vectors are blocked. The rebinding test proves pinning.
- The canary test finds 0 leaks.
- No `filter_var`-only classification remains in `src/`.

## 18. Definition of Done
Green matrix, threat model updated, report, approval.

## 19. Known risks
- `dns_get_record` behavior varies by platform (it may not return AAAA in some containers). `DnsResolver` is a seam. Document the platform requirements.
- Hosts with `intl` missing cannot use IDN hosts (they are rejected). This is documented.

## 20. AI-agent execution instructions
Adversarial mindset: for every control, write the attack test first, see it fail against the interim implementation, then implement. Never add a configuration switch that disables TLS verification, signature verification or redirect blocking.
