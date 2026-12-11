# P5: HTTP Transport and Delivery Pipeline

## 1. Objective
Replace the fake transport with a production HTTP transport and complete the delivery pipeline. That covers the envelope, headers, HMAC signing with the current secret, an interim private-IP guard, pinned connections, response limits, and classification into the failure taxonomy.

## 2. Scope
`HttpTransportDriver` (Guzzle constraints per [transport-contracts](../api/transport-contracts.md#guzzle-implementation-constraints-p5)); `ResponseClassifier` + the failure catalog; `RetryAfterParser`; pipeline stages `BuildRequest` (envelope, headers, `webhook-timestamp`), `Sign` (`HmacSha256Signer`, current secret only), `ResolveDestination` (an interim `BasicDestinationGuard`: resolve A/AAAA, block using `filter_var` private and reserved flags plus loopback and link-local, pin; replaced by `SsrfGuard` in P7b), `Send`, `Classify`, `Complete` (all outcomes); endpoint gates (archived → cancel, disabled → defer); lease clamp; the events `DeliverySucceeded`, `DeliveryAttemptFailed`; attempt rows with excerpt, duration and versions.

## 3. Explicit non-scope
The exponential retry policy (P6, the interim fixed policy remains); dead-letter tooling (P6); previous-secret dual signing and full SSRF (P7b); the circuit breaker (P9; the `CircuitGate` stage is wired with a `NoopCircuitBreaker` that always allows).

## 4. Prerequisites
P4. P7a is optional.

## 5. Architectural decisions applied
ADR-010, ADR-013, ADR-018 (interim), ADR-020, ADR-017 (byte-stable envelope).

## 6. Required components
Transport, classifier, signer, pipeline stages, local test receiver.

## 7. Required contracts
`TransportDriver` (final), `SignatureSigner`, `DnsResolver`, `CircuitBreaker` (interface + Noop).

## 8. Database changes
None.

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `src/Infrastructure/Http/*` | Transport, classifier, Retry-After parser |
| `src/Infrastructure/Security/HmacSha256Signer.php` | Signing |
| `src/Infrastructure/Security/BasicDestinationGuard.php` | Interim guard (deleted in P7b) |
| `src/Application/Pipeline/Stages/*` | All stages |
| `tests/Support/Receiver/*` | Scripted HTTP(S) receiver |

## 10. Implementation tasks
1. Transport with streaming read and cap, `on_stats` IP capture, `CURLOPT_RESOLVE` from pinned addresses, protocols restricted, `decode_content = false`, `Accept-Encoding: identity`, explicit proxy.
2. Classifier (exhaustive catalog), Retry-After parser.
3. Envelope via the serializer (P2 golden files), headers per spec, signing.
4. Endpoint gates and lease clamp.
5. Complete all outcomes, with attempt rows storing the redacted excerpt (basic redactor; full rules in P7) and `endpoint_config_version` + `secret_version`.
6. Settle after terminal outcomes. Events after commit.
7. The scripted receiver with a TLS test CA.

## 11. Unit tests
`ResponseClassifierTest` (catalog + sweep), `RetryAfterParserTest`, `SignerTest`, `HeaderBuilderTest`, `LeaseClampTest`, `EndpointGateTest`.

## 12. Integration tests
`HttpDeliverySuccessTest`, `EnvelopeBytesStableTest` (two attempts give identical bodies), `HeadersTest`, `TimeoutTest` (connect and total), `ResponseLimitTest`, `NoRedirectTest`, `TlsVerificationTest`, `PinnedConnectionTest` (`on_stats` IP = pinned), `ArchivedEndpointCancelsTest`, `DisabledEndpointDefersTest` (no attempt consumed), `InterimGuardBlocksLoopbackTest`.

## 13. Failure tests
Toxiproxy reset and timeout give transient. A huge response is capped. FI-2 (kill after the response), short form.

## 14. Security considerations
`verify` is never false. Redirects are never followed. Interim guard limits are documented: **the build is not releasable until P7b**. Secrets are decrypted per attempt and not retained.

## 15. Dependencies on other phases
P4. It blocks P6, P7b and P9.

## 16. Deliverables
End-to-end delivery over HTTPS to real (test) endpoints with the correct headers, signatures and classification.

## 17. Acceptance criteria
Signatures verify with an independent implementation (a test-only verifier written separately from the signer, plus the Standard Webhooks vectors if P7a is done). Every failure catalog entry is reachable through the receiver or Toxiproxy. No transport call happens inside a transaction.

## 18. Definition of Done
Green matrix. Report notes the interim SSRF state explicitly. Approval.

## 19. Known risks
- `CURLOPT_RESOLVE` with IPv6 requires bracket syntax `host:443:[2001:db8::1]`. Test with an IPv6-capable resolver stub.
- Guzzle handler differences (curl versus stream). Require the curl handler and fail at boot (`TransportMisconfigured`) if `ext-curl` is missing.

## 20. AI-agent execution instructions
Do not implement retry math beyond the interim policy. Do not follow redirects even "for convenience". Keep classification in one class. If the receiver needs a behavior that is not present, extend the scripted receiver rather than mocking Guzzle.
