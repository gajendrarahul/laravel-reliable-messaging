# Unit Testing

Unit tests cover the Domain and the Application layers with contracts faked. They need no database or network and must run in under 10 s in total.

## Required unit test classes

| Class under test | Test | Key cases |
|---|---|---|
| `EventType` | `EventTypeTest` | Valid patterns, 150-char limit, uppercase rejected, `..` rejected |
| `SubscriptionMatcher` | `SubscriptionMatcherTest` | Exact; `order.*` matches `order.placed` and `order.item.added` but not `orders.x` or `order`; `*` matches all; empty list invalid |
| `DeliveryPlan` | `DeliveryPlanTest` | Deterministic order (sorted by endpoint id); archived excluded; disabled included; zero endpoints gives an empty plan |
| `MessageSettlement` | `MessageSettlementTest` | The truth table for every combination of delivery statuses |
| `ExponentialJitterRetryPolicy` | `ExponentialJitterRetryPolicyTest` | Bounds per attempt; delay ≥ 1; Retry-After raise and cap; non-transient gives deadLetter; exhaustion gives deadLetter; distribution sample |
| `RetryAfterParser` | `RetryAfterParserTest` | Delta, HTTP-date, past date (0 → ignored), garbage, negative, huge |
| `ResponseClassifier` | `ResponseClassifierTest` | The full failure catalog; 100–599 sweep; overrides; forbidden overrides |
| `CircuitTransitions` | `CircuitTransitionsTest` | Every transition row, cooldown sequence, ignored outcomes |
| `IpRangePolicy` | `IpRangePolicyTest` | Every blocked range boundary; IPv4-mapped, NAT64 and 6to4 unwrapping; allowlist precedence; metadata cannot be allowlisted |
| `UrlPolicy` | `UrlPolicyTest` | Userinfo, fragment, scheme, port, IDNA, integer and octal IPv4 forms |
| `HmacSha256Signer` | `SignerTest` + vectors | Vectors (I-56); multiple secrets; secret decoding errors |
| `StandardWebhooksVerifier` | `VerifierTest` | Each rejection reason; multiple secrets; unknown versions ignored; constant-time path |
| `Redactor` | `RedactorTest` | Each rule; base64 and hex secret forms; truncation; control characters |
| `JsonMessageSerializer` | `SerializerTest` | Canonical flags; depth limit; envelope byte stability (golden files); `data` spliced verbatim |
| `PayloadPolicy` | `PayloadPolicyTest` | Size limit exactly at, over and under the limit |
| `ConfigValidator` | `ConfigValidatorCircuitTest`, `…DatabaseTest`, `…EndpointTest`, `…HttpTest`, `…InboxTest`, `…SecurityTest`, `StatusOverrideValidationTest` | Lease constraint; ranges; forbidden overrides. Unknown keys are ignored without a warning |
| `TenantScope` | `TenantScopeTest` | `deactivate` runs on exceptions; connections are closed beyond the limit |
| `DeliveryPipeline` stages | `PipelineStageOrderTest`, `EndpointGateTest` | The order of the stages; the endpoint gate. The other stages are tested against real databases (`BeginAttemptTest`, `CompleteTest`, `CircuitOpenDefersTest`, `InternalErrorTest`) |
| `MessagingFake` | `MessagingFakeTest` | Assertions pass and fail correctly |

## Conventions

- One behavior per test method, named `test_<behavior>_<condition>`.
- No mocks of value objects. Fakes for contracts (such as `FakeTransport`) are **not** used for SQL behavior, and there are no in-memory repositories.
- Golden files for envelopes live in `tests/Fixtures/envelope/`, and the signature vectors in `tests/Fixtures/standard-webhooks-vectors.json`. Changing one requires a CHANGELOG entry, because the change is visible on the wire.
