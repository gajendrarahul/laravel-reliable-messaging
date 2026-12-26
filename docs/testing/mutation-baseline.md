# Mutation testing baseline

Mutation testing (Infection) covers `src/Domain` only ([testing-strategy](testing-strategy.md)). The target of the plan
is a covered-code MSI of at least 75%.

Infection was removed from 2026-12-16 to 2026-12-26 because of an advisory in `colinodell/json5`
([OD-24](../architecture/open-decisions.md)). Version 3.1.1 fixes it, so `composer mutation` and the nightly `mutation`
job are back, and the job fails below 75%.

| | Value |
|---|---|
| Date | 2026-12-26 (first measured on 2026-12-15) |
| Scope | `src/Domain` |
| Tests it runs | the `Unit` and `Security` suites (`infection.json5`): the suites that need no database |
| Mutants | 1,433 (1,383) |
| Killed by tests | 1,249, and 1 error (1,205) |
| Escaped | 183 (178) |
| Not covered | 0 |
| Covered-code MSI | **87%** (the first run, with `Unit` only, was 77% on 1,073 mutants) |
| PHP | 8.3, stable dependencies, in a Docker copy without `intl` |

The run needs a coverage driver. The development machine has none (no pcov, Xdebug or phpdbg), so the run was made in a copy of the repository inside the
`lrm-php:8.3-pcov` image (`docker/php/Dockerfile` plus `pecl install pcov`; `composer update`, then `vendor/bin/infection --threads=4`). `composer mutation` did the
same on a machine that has a driver.

The first run was 77%. Most of the survivors were not gaps in the domain's tests: `Security` was not in the suites
Infection ran, so the tests of the IP policy, URL policy, signing and redaction rules were not counted. With those in
the run it was 82%. The rest was closed with tests for what was really unspecified:

- `tests/Security/IpRangeMaskTest.php`: the network each prefix length leaves (all 33 IPv4 lengths and an IPv6 one that
  stops inside a byte), the edges of a range, and the reasons a bad range is refused.
- `tests/Unit/CircuitTransitionsBoundariesTest.php`: the instant a probe counts as lost, rounding of a wait, which
  transitions write, which timestamp wins, and the cooldown.
- `tests/Unit/EndpointPolicyBoundariesTest.php`: the last value each limit accepts and the first it refuses, and the
  defaults of `HealthThresholds`.

## What is left (178 on 2026-12-15; the 5 since then were not looked at)

The survivors are mostly of these kinds, and none was judged worth a test of its own:

- error-message text built by concatenation, where the test checks the message's field and cause but not every word;
- one-off arithmetic on defaults of value objects (`SourceDefinition`, `RecordOptions`, `HealthStatus`);
- casts that strict types make equivalent (`(string) inet_pton(...)`), and `max(0, ...)` guards that cannot be reached;
- `Redactor` truncation edges and the partial-secret scan (20 survivors), the largest group that may deserve tests.

The list is in `build/infection.log` after a run. A release candidate that lowers the MSI by more than 2 points
should explain why.
