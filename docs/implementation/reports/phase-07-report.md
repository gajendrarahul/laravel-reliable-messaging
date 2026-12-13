# Phase 7 report: security

Date: 2026-12-12.

Approved by the maintainer on 2026-12-13 and committed as eight commits (seven code, one docs; not yet pushed). Each code commit passed pint, PHPStan, deptrac and PHPUnit (`pgsql18`, `mysql84`) on its own.

## Completed functionality

**Protection against requests to internal addresses (`SsrfGuard`, replaces the interim guard)**

- `UrlPolicy` splits the URL itself (no `parse_url`) and returns a rebuilt URL. That URL is the one that is requested (`Destination::url`), so what was checked is what is sent. It refuses user info, fragments, backslashes, escapes in the host, every spelling of an IPv4 address that curl reads other than four plain decimals, labels that are too long or empty, and hosts that cannot be turned into ASCII (IDNA through `intl`; without it, non-ASCII hosts are refused).
- `IpRangePolicy` compares binary addresses. IPv4-mapped, NAT64, local-use NAT64 (the RFC 6052 layout, with its zero byte), 6to4 and IPv4-compatible addresses are judged by the IPv4 address inside. What is not a canonical address is blocked. `security.allowed_cidrs` opens only what is inside it, `security.extra_blocked_cidrs` blocks more, and no allowed range may cover a cloud metadata address in any spelling (the boot stops).
- `localhost` and `*.localhost` are refused without asking DNS. Port 80 is allowed for `http` URLs only. Plain http still needs both flags.
- Endpoint URLs go through the same guard when they are saved, before the transaction opens. A name that does not resolve yet is saved.

**Signatures and secrets**

- During a rotation's overlap each delivery carries two signatures, the current secret first. Whether the overlap has ended is decided by the database clock. Attempts store `secret_version`. A secret that cannot be decrypted, either of the two, sends nothing and dead-letters.
- `StandardWebhooksVerifier` (with `InboundSignatureVerifier`, `InboundSecretProvider`, `InboundSecret`, `InboundSecrets`, `VerificationResult`, `RejectionReason`), `ConfigInboundSecretProvider`, and container bindings that read `inbox.sources.*.secrets` and `security.signature_tolerance_seconds`.
- The redactor (renamed from `BasicRedactor`) also removes `token=...`, `password: ...`, JSON forms and URL user info, and the key bytes and URL-safe base64 of known secrets. `RedactionRules` has the sensitive header names, the header allowlist (a sensitive header is never kept) and the URL form for logs.

## Files created / modified

| Area | Created | Modified |
|---|---|---|
| Domain | `Security/{IpRangePolicy,UrlPolicy,ParsedUrl,RedactionRules,InboundSecret,InboundSecrets}`, `Inbox/{VerificationResult,RejectionReason}` | `Security/Redactor` (was `BasicRedactor`), `Transport/Destination` (`url`), `Endpoint/{StoredSecret,EndpointPolicy}` |
| Contracts | `InboundSignatureVerifier`, `InboundSecretProvider` | none |
| Application | none | `Endpoints/EndpointManager` (save-time check), `Pipeline/Stages/{Sign,Send,Classify}` |
| Infrastructure | `Security/{SsrfGuard,StandardWebhooksVerifier,ConfigInboundSecretProvider}` | `Database/Repositories/DbEndpointRepository` (previous secret), `Http/HttpTransportDriver` (no `filter_var`) |
| Integration | none | `Laravel/{Settings,ConfigValidator,ReliableMessagingServiceProvider}` |
| Removed | `Infrastructure/Security/BasicDestinationGuard`, `tests/Unit/BasicDestinationGuardTest` | |
| Config | none | `phpunit.xml.dist` (`ignoreIndirectDeprecations`) |
| Tests | `tests/Security/*` (11 files), `tests/Fixtures/standard-webhooks-vectors.json`, and in `tests/Integration`: `RotationDualSignatureTest`, `DnsRebindingTest`, `CanarySecretTest`, `SecretAtRestTest`, `InsecureSchemeTest`, `EndpointSaveValidationTest`, `InboundSecretProviderTest`; `tests/Unit/ConfigValidatorSecurityTest`; support classes `SequencedDnsResolver`, `SettableClock` | `SsrfIntegrationTest` (was `InterimGuardBlocksLoopbackTest`), `TlsVerificationTest`, `RecordingLogger`, `EndpointTestCase`, `LoopbackGuard` |
| Docs | this report | `ssrf-protection` (interim note removed), `threat-model` (reviewed), `contracts`, `consistency-review` (I-56 to I-65), `open-decisions` (OD-20), `CHANGELOG`, `status` |

## Database changes

None.

## Tests executed and results

| Command | Result |
|---|---|
| `composer ci` with `LRM_TEST_DATABASES=pgsql18,mysql84` (PHP 8.4.20) | pint, PHPStan level 9, deptrac: clean. PHPUnit: **OK (1775 tests, 58893 assertions)**. It was 1142 before this phase. |
| `php8.5 vendor/bin/phpunit`, same databases | OK (1775 tests, 58928 assertions) |
| `php8.5 vendor/bin/phpunit` on all four databases | OK (2396 tests, 85184 assertions) |

**Found after the first report, from the nightly run on `main`:**

- The nightly run failed on the two PHP 8.5 jobs that use the lowest dependencies (Laravel 12, `orchestra/testbench-core` 10.0.0). That testbench version reads `PDO::MYSQL_ATTR_SSL_CA`, which PHP 8.5 deprecates, and `failOnDeprecation` turned it into exit code 1. This was already on `main` and is not from Phase 7. Fix: `ignoreIndirectDeprecations="true"` on `<source>` in `phpunit.xml.dist`. Deprecations raised by our own `src` still fail the build.
- Reproducing that on the lowest set showed a bug in two of my Phase 7 tests: `EndpointSaveValidationTest` used `pgsql18` and `InsecureSchemeTest` used `pgsql18` and `mysql84` as fixed servers. They passed here only because those servers were running. CI starts one server per job, so they would have failed there. Both now use `TestServers::cases()`, like every other database test.
- Re-run on the lowest set, PHP 8.5, one server each: pgsql15 OK (1461 tests, one expected skip) and mysql84 OK (1461 tests). Whole suite on PHP 8.5 with all four servers: OK (2396 tests).

**PHP 8.3 (2026-12-13):** run in Docker (PHP 8.3.37 with a fresh `composer update --prefer-stable`, `pgsql18` and `mysql84`): 1782 tests, 2 failures, both `TimeoutTest::test_a_connection_that_never_completes_ends_at_the_connect_timeout`, the known libcurl issue below (recorded as `request_timeout`, alpine's newer libcurl). Nothing from this phase fails. GitHub CI also runs it once this is pushed. One earlier full run failed `LayerTest`, because a doc comment in a Domain class named a Contracts interface. It was fixed and the suite re-run.

## Acceptance criteria

| Criterion | Evidence |
|---|---|
| The vectors pass | `StandardWebhooksVectorsTest`: the signer produces each vector, the verifier accepts it, and any change to body, id, timestamp or secret is rejected. **Caveat, I-56:** the specification publishes no fixed secret and signature pair. Inputs are from the specification and its reference tests; signatures were computed from its formula by Python and PHP, which agree. The reference library was not run (it is downloaded code). |
| All SSRF vectors are blocked | `SsrfVectorsTest` (247 tests: every blocked range at first, middle and last address, as a resolved name and as a literal, mapped/NAT64/6to4, numeric forms, localhost, mixed answers, strange resolver answers, ports, schemes, allow and block ranges), `IpRangePolicyTest` (166, including a sweep of 262,144 IPv4 addresses against PHP's filters), `UrlPolicyTest` (111) |
| The rebinding test proves pinning | `DnsRebindingTest`: one lookup per attempt and the connection goes to the checked address; the next attempt is re-checked and blocked when the name now points inside; a public answer next to a private one is blocked; an address outside the allowed range is not reached even though something listens |
| The canary test finds 0 leaks | `CanarySecretTest` on both engines: success, echoing receiver, permanent error, redirect, refused connection, blocked address, unreadable secret, create/update/rotate/archive, invalid secrets. Zero hits in logs, events, exceptions and every database column but ciphertext. It did find the key bytes in a stored excerpt, which led to I-64. |
| No `filter_var`-only classification remains in `src/` | `NoSecurityOffSwitchTest::test_no_address_is_classified_with_php_filters_alone` (no `filter_var` at all remains in `src/`) |
| Rotation | `RotationDualSignatureTest`: two signatures during the overlap, one after, a receiver with only the old secret validates, `secret_version` on the attempt, an unreadable previous secret stops the delivery |
| Secrets at rest with `APP_PREVIOUS_KEYS` | `SecretAtRestTest` |
| Constant-time comparison | `ConstantTimeRuleTest` (scans `src/Infrastructure/Security`, and proves the scan catches a violation) |
| No switch to turn a check off | `NoSecurityOffSwitchTest` (source patterns and config keys) |
| Failure tests of section 13 | DNS timeout: `FailureCatalogTest` and `SsrfVectorsTest`. Undecryptable secret: `FailureCatalogTest`, `SecretAtRestTest`, `RotationDualSignatureTest`. Pin mismatch: `PinnedConnectionTest` |

Test names that differ from the phase file: `RedirectTest` is `NoRedirectTest` (P5); `SsrfIntegrationTest` is the renamed interim test; `AllowlistValidationTest` is covered by `IpRangePolicyTest`, `ConfigValidatorSecurityTest` and `EndpointSaveValidationTest`; `SecretValueObjectRedactionTest` covers `InboundSecret` (the outbound one is `SigningSecretRedactionTest`); `SignatureRoundTripTest` is `VerifierTest` and `SignerTest`.

## Deviations and decisions

I-56 to I-65 in [consistency-review](../../architecture/consistency-review.md), and OD-20 in [open-decisions](../../architecture/open-decisions.md), which needs review.

## Known issues and risks

- **ProxyDelegationWarningTest and the security health checks** (`ssrf_delegated_to_proxy`, allowed ranges, insecure flags, undecryptable secrets) need `messaging:health`, built in P10. The guard still checks every address when a proxy is set; only pinning is impossible then.
- A secret echoed back in pieces (not its whole value, base64, hex or key bytes) is not recognized by the redactor. A debug stack trace can show a string argument; set `zend.exception_ignore_args=On` in production (documented in the threat model).
- `EndpointPolicy` still asks for non-ASCII host names to be written in punycode when saving; sending converts them with `intl`.
- The known libcurl timeout-code issue from P5 (`TimeoutTest` on libcurl 8.23) is unchanged.
- `dns_get_record` may not return AAAA records on some platforms (documented in the threat model).

## Remaining work for later phases

- P8: the inbox controller uses `InboundSignatureVerifier`; extend the `CanarySecretTest` to the inbound flow; header allowlist test (`HeaderAllowlistTest`) uses `RedactionRules::allowedHeaders`.
- P10: security health checks, `StructuredLogger`, `LogInjectionTest`, `ProxyDelegationWarningTest`.

## Ready for review: yes
