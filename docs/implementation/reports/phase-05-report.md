# Phase 5 report: HTTP transport and delivery pipeline

Date: 2026-12-11.

> **This build is not releasable.** The check that stops requests to internal addresses (SSRF) is the interim `BasicDestinationGuard`. P7b replaces it. See "Known issues and risks".

## Completed functionality

`outbox:work` now delivers messages over HTTPS. For each delivery the pipeline runs, in order:

`LoadDeliveryContext` → `EndpointGate` → `CircuitGate` → `BeginAttempt` → `BuildRequest` → `Sign` → `ResolveDestination` → `Send` → `Classify` → `Complete`

- **Request:** the byte-stable envelope with the `webhook-*` headers, signed with the endpoint's current secret (Standard Webhooks `v1`). The secret is decrypted for each attempt. If it cannot be read, nothing is sent.
- **Destination:** the host is resolved, every address is checked, and the connection is pinned to the checked addresses. A connection to any other address discards the response.
- **Transport:** certificates are always checked, redirects are never followed, proxy environment variables are ignored, and the response body is capped.
- **Outcome:** every result gets one failure class and code from the catalog. The attempt row stores the status, duration, `Retry-After`, secret version and a redacted excerpt of the response.
- **Events:** `DeliverySucceeded` and `DeliveryAttemptFailed`, after commit.
- `CircuitGate` is wired to a `NoopCircuitBreaker` until P9.

The archived and disabled endpoint gates and the lease clamp were already built in P4 (I-34). P5 adds their tests.

## Files created / modified

| Area | Created | Modified |
|---|---|---|
| Domain | `Transport/` (`FailureCode`, `Classification`, `ResponseClassifier`, `RetryAfterParser`, `Destination`), `Security/` (`BasicRedactor`, `SignatureHeaders`), `Circuit/`, `Endpoint/StoredSecret`, two exceptions | `TransportRequest`, `TransportResult`, `AttemptRecord` |
| Contracts and events | `CircuitBreaker`, `DestinationGuard`, `DnsResolver`, `SignatureSigner`, `DeliverySucceeded`, `DeliveryAttemptFailed` | `EndpointRepository` |
| Application | stages `CircuitGate`, `BuildRequest`, `Sign`, `ResolveDestination`, `Classify` | `Send`, `Complete`, `DeliveryPipeline`, `DeliveryState`, `AttemptCompletion`, `EffectiveTimeouts` |
| Infrastructure | `Http/HttpTransportDriver`, `Http/ResponseBuffer`, `Security/HmacSha256Signer`, `Security/BasicDestinationGuard`, `Security/SystemDnsResolver`, `Circuit/NoopCircuitBreaker` | attempt and endpoint repositories |
| Laravel and Testing | `Testing/StaticDnsResolver` | service provider, `Settings`, `ConfigValidator`, `OutboxWorkCommand` |
| Tests | a scripted HTTP and TLS receiver with a test CA generated at run time, an independent signature verifier, 9 unit test files, 12 integration test files, 2 failure test files | dispatch test support and 4 existing tests |
| Tooling | | `deptrac.layers.yaml` (PSR-7 layer), `docker-compose.test.yml` (Toxiproxy), CI workflow (Toxiproxy, `openssl` and `sockets` extensions) |

Docs updated: transport-contracts, contracts, artisan-commands, dependency-rules, logging, ssrf-protection, consistency-review, open-decisions, README, CHANGELOG.

## Database changes

None. The existing attempt columns `response_excerpt`, `secret_version` and `retry_after_seconds` are now written.

## Tests executed and results

PHP 8.4.20, Laravel 13, Redis 8, Toxiproxy 2.12.0.

| Run | Result |
|---|---|
| `LRM_TEST_TOXIPROXY_PORT=8474 LRM_TEST_REDIS_PORT=63790 LRM_TEST_DATABASES=pgsql15,pgsql18,mysql84,mysql9 composer ci` | 1437 tests, 34806 assertions, 0 failures; Pint, PHPStan level 9 and deptrac clean |
| Tests per server in that run | `pgsql15` 238, `pgsql18` 238, `mysql84` 239, `mysql9` 239; 483 need no database |
| Lowest dependencies with Laravel 12.77.0 and Guzzle 7.17.4 (scratch copy), `pgsql18,mysql84` | 960 tests pass; PHPStan clean after fixing four findings in test files |
| PHP 8.3.37, `php -l` on `src`, `tests`, `config` and `phpstan` | no syntax errors |
| PHP 8.3.37, Unit suite, lowest dependencies | 445 tests pass |
| Failure, Concurrency and HTTP delivery tests, three times in a row, `pgsql18,mysql84` | 169 tests, all pass each time |

By hand: the real DNS resolver, the guard and the transport sent one `POST` to `https://example.com/`. It connected over verified, pinned TLS and got HTTP 405, as expected from that site.

**Not run:** the whole suite on PHP 8.3 or 8.5, CI itself (nothing is pushed, so the Toxiproxy step in the workflow has not run), and mutation testing with Infection.

## Acceptance criteria

| Criterion | Evidence |
|---|---|
| Signatures verify with an independent implementation | `tests/Support/IndependentVerifier` computes HMAC by hand (RFC 2104). It checks what the receiver actually got in `HttpDeliverySuccessTest`, and the signer in `SignerTest`, which also compares against a value computed with Python. The Standard Webhooks vectors wait for P7a. |
| Every failure catalog entry is reachable | All 35 outbound codes are produced by an integration or failure test: receiver answers and refusals in `FailureCatalogTest`, then `TimeoutTest`, `TlsVerificationTest`, `PinnedConnectionTest` and `NetworkFaultTest`. |
| No transport call happens inside a transaction | `HttpDeliverySuccessTest::test_nothing_is_sent_inside_a_transaction` |
| Toxiproxy reset and timeout give transient (§13) | `NetworkFaultTest`: reset, swallowed request, slow answer, cut-off answer |
| A huge response is capped (§13) | `ResponseLimitTest` |
| FI-2, kill after the response (§13) | `CrashAfterResponseTest`: the receiver gets the same `webhook-id` twice; attempts are `abandoned`, `delivered` |
| `verify` is never false (§14) | `TlsVerificationTest`; `ConfigValidatorHttpTest` rejects `ca_bundle = false` |
| Redirects are never followed (§14) | `NoRedirectTest` |

## Deviations and decisions

Findings I-42 to I-49 in [consistency-review](../../architecture/consistency-review.md). The ones that matter most:

- **I-43:** the documented `stream: true` option would have silently turned DNS pinning off. The driver uses the curl handler with a size-capped sink instead.
- **I-42:** the classifier and `Retry-After` parser are in `Domain\Transport`, not `Infrastructure\Http`, so that the layer rules hold.
- **I-46:** PHP's `filter_var` flags let some internal ranges through, so the interim guard lists them itself.
- **I-48:** for the maintainer: `guzzlehttp/psr7` and the PSR-7 interfaces are used but only installed through Guzzle. Listing them in `composer.json` needs an ADR.

New choice for review: **OD-18**. OD-16 is closed.

## Known issues and risks

1. **Interim SSRF guard. Do not release before P7b.** It ignores `security.allowed_cidrs` and `security.extra_blocked_cidrs`, so a range an operator adds is **not** blocked. Endpoints are not checked when saved. Non-ASCII host names are rejected.
2. **Secret rotation:** only the new secret signs. Until P7b adds the second signature, a receiver still on the old secret rejects every delivery after a rotation.
3. **Response excerpts** are redacted by a basic redactor (the endpoint's secret, the signature, common credential patterns). A receiver that echoes the payload gets that data stored. `http.response_excerpt_bytes = 0` stores none. Full rules are P7.
4. **Retries** still use the fixed delay. `Retry-After` is stored but not yet obeyed (P6).
5. DNS lookups are not covered by the HTTP timeouts. The lease safety margin absorbs a slow resolver, but not an extremely slow one; the delivery would then be recovered and sent again.
6. The system resolver asks DNS only, so a host that exists only in `/etc/hosts` is reported as not found.
7. With `http.proxy` set, the connection cannot be pinned; the proxy must restrict where it connects.
8. The pin check runs after the transfer. It is a second line of defence behind `CURLOPT_RESOLVE`, not a way to stop a request.
9. Workers now need a valid `APP_KEY`, because they decrypt endpoint secrets.
10. The Toxiproxy service uses host networking, so those tests run on Linux only. They are skipped unless `LRM_TEST_TOXIPROXY_PORT` is set.

## Remaining work for later phases

- **P6:** exponential backoff, obeying `Retry-After`, `status_overrides`, dead-letter tooling.
- **P7:** `SsrfGuard`, dual signatures during rotation, the full redactor, published signature vectors, inbound verification.
- **P9:** the real circuit breaker behind `CircuitGate`.
- **P10:** the standard log context keys and the `delivery_succeeded` event toggle.

## Ready for review: yes
