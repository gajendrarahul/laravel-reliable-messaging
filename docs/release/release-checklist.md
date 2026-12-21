# Release Checklist

Copy this list into the release issue and check off each item with an evidence link.

## Code and tests
- [ ] The CI matrix is green: PHP × Laravel × database (see [compatibility-matrix](compatibility-matrix.md)), updated with the actually tested cells
- [ ] Concurrency (long), failure injection FI-1…FI-11 and chaos (S2) are green on both engines within the last 7 days
- [ ] Security suite green, `composer audit` clean, canary test 0 hits
- [ ] PHPStan level 9 with no `src/` baseline entries, Pint clean, deptrac 0 violations
- [ ] Mutation MSI ≥ 75% for `src/Domain` (Infection is removed for now, OD-24: restore it, or run it in a throwaway copy, see [mutation-baseline](../testing/mutation-baseline.md))
- [ ] Coverage thresholds met (S12)
- [ ] Fresh-install test green on Laravel 12 and 13 with PostgreSQL and MySQL

## Correctness and success criteria
- [ ] S1–S19 met or waived in writing ([success-criteria](../product/success-criteria.md))
- [ ] No open item in the [consistency-review](../architecture/consistency-review.md) "Implementation-time findings" section
- [ ] Open decisions resolved or explicitly deferred with the user's agreement (OD-02 required; OD-01 is closed)

## Performance
- [ ] Benchmarks run on the reference environment. Raw results committed. No regression over 15% compared with the previous release (from 1.0.1 onward).

## Documentation
- [ ] README guarantees section states at-least-once, unordered, and receiver deduplication on `webhook-id`
- [ ] The receiver verification guide is tested against the real signer
- [ ] UPGRADE.md (from 1.1 onward), CHANGELOG.md updated
- [ ] SECURITY.md with a disclosure contact
- [ ] Docs reconciled with the implementation (P12 task 2)

## Security review
- [ ] [threat-model](../security/threat-model.md) reviewed for changes
- [ ] SSRF vector list reviewed against newly published bypass techniques
- [ ] Standard Webhooks vectors re-run against the current specification version

## Publication (user approval required for each)
- [ ] Version number decided (semver)
- [ ] Tag created and pushed
- [ ] Packagist updated
- [ ] Release notes published
