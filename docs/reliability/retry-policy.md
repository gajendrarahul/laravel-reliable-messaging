# Retry Policy

## Algorithm: exponential backoff with full jitter

For the attempt `n` that just failed (n ≥ 1):

```
cap_n   = min(max_delay, initial_delay × multiplier^(n−1))
delay   = random_uniform_int(0, cap_n)                      // full jitter
if honor_retry_after and retry_after is present (transient failures only):
    delay = max(delay, min(retry_after, retry_after_max))
delay   = max(delay, 1)                                     // never 0: avoid hot loops on the same row
```

Defaults: `initial_delay = 5`, `multiplier = 2`, `max_delay = 3600`, `max_attempts = 12`, `retry_after_max = 3600`.

| Failed attempt n | cap_n (s) | Expected delay ≈ cap/2 |
|---|---|---|
| 1 | 5 | 2.5 s |
| 2 | 10 | 5 s |
| 3 | 20 | 10 s |
| 4 | 40 | 20 s |
| 5 | 80 | 40 s |
| 6 | 160 | 80 s |
| 7 | 320 | 160 s |
| 8 | 640 | 320 s |
| 9 | 1280 | 640 s |
| 10 | 2560 | 21 min |
| 11 | 3600 | 30 min |
| 12 | n/a | dead-letter (attempts exhausted) |

The worst-case total wait across 11 retries is ≈ 2.4 h (the sum of the caps) and the expected wait is ≈ 1.2 h. This *retry horizon* matters for receivers and for inbox retention guidance.

**Why full jitter:** after an endpoint outage, thousands of deliveries fail at nearly the same moment. Full jitter spreads their retries uniformly across `[0, cap]`, which avoids synchronized retry storms that would knock the endpoint over again. This is the reasoning in ADR-008.

**Randomness:** `RandomSource` (default `random_int`, a CSPRNG). Tests inject a seeded source.

**Overflow safety:** `multiplier^(n−1)` is computed in float and clamped before converting to int. With `n ≤ 50` (the maximum configurable attempts) there is no overflow.

## Retry-After

- Parsed from `429`, `503` and (if present) any other transient response. Both delta-seconds (`120`) and HTTP-date (`Wed, 21 Oct 2026 07:28:00 GMT`, converted against the worker clock) are accepted.
- An invalid or negative value is ignored. A value larger than `retry_after_max` is capped. Retry-After never *shortens* the jittered delay. It only raises it.
- It is stored in `outbox_attempts.retry_after_seconds`.
- It is not applied to the circuit breaker: Retry-After schedules this delivery, while the breaker governs the endpoint.

## Which failures retry

Only `transient`. `permanent`, `security` and `configuration` dead-letter immediately ([failure-handling](failure-handling.md)). The pipeline enforces this regardless of the `RetryPolicy` implementation.

## Attempt counting rules (summary)

| Event | attempt_count |
|---|---|
| Begin-attempt before HTTP or processing | +1 |
| Circuit open, probe held, endpoint disabled (deferral) | unchanged (deferral_count +1) |
| Held back for too long (`deferral_expired`) | unchanged; the delivery is dead-lettered |
| Worker shutdown before starting the item (release) | unchanged |
| Lease expired with the attempt not started | unchanged |
| Lease expired with the attempt started (`abandoned`) | already counted, so no change. The abandoned attempt is a failure. |
| Operator replay | unchanged. `max_attempts` is raised by the budget instead. |

## Retry lifecycle

```mermaid
stateDiagram-v2
    direction LR
    [*] --> pending
    pending --> in_flight: claim
    in_flight --> attempting: begin-attempt (attempt_count+1)
    in_flight --> pending: deferral (no attempt)
    attempting --> delivered: 2xx
    attempting --> classify: failure
    classify --> dead_lettered: class ≠ transient
    classify --> exhausted_check: transient
    exhausted_check --> dead_lettered: attempt_count ≥ max_attempts
    exhausted_check --> pending: delay = fulljitter(n) ⊔ Retry-After → available_at = db_now()+delay
    attempting --> abandoned: crash / lease expiry (recovery)
    abandoned --> exhausted_check
    dead_lettered --> pending: operator replay (max_attempts += budget)
    delivered --> [*]
```

`attempting` and `classify` are logical sub-states of `in_flight`. They are not stored statuses.

## Inbox retries

The same algorithm and defaults, with per-source `max_attempts`. Classification: `PermanentProcessingFailure` is permanent. Every other throwable is transient. Retry-After does not apply.

## Verification

- `ExponentialJitterRetryPolicyTest`: a seeded RandomSource checks the bounds for each n, that delay is ≥ 1 and ≤ cap, and that Retry-After raises but never lowers the delay and is capped.
- A distribution test: 100k samples for n = 5 give a mean of 40 ± 1 s and a uniform histogram (chi-square p > 0.01).
- `ReleaseTest`, `CircuitOpenDefersTest`, `DisabledEndpointDefersTest` and `RecoveryUnstartedTest` (integration): deferrals, releases and unstarted lease expiries leave `attempt_count` unchanged.
