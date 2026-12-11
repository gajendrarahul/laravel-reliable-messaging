# P12: Documentation and Public Release

## 1. Objective
Publish v1.0.0 with user-facing documentation that matches the implemented behavior, a verified compatibility matrix, and a completed release checklist.

## 2. Scope
The package `README.md` (install, quick start, guarantees with the duplicate warning, the receiver guide); user guides (recording, endpoints, receiving webhooks, tenancy adapters with worked examples for common tenancy approaches, operations, upgrading); the receiver verification guide with code samples for verifying LRM signatures; a Prometheus adapter example; a custom `InboundSignatureVerifier` example; the final [compatibility-matrix](../release/compatibility-matrix.md); `CHANGELOG.md`; `SECURITY.md` (disclosure policy); the license (OD-02); git tag and Packagist submission **only after explicit user approval**.

## 3. Explicit non-scope
New features; marketing site.

## 4. Prerequisites
P11 accepted.

## 5. Architectural decisions applied
[versioning-policy](../release/versioning-policy.md).

## 6. Required components
Documentation.

## 7. Required contracts
None.

## 8. Database changes
None.

## 9. File and directory responsibilities
| Path | Responsibility |
|---|---|
| `README.md` | Entry point |
| `docs/guides/*` | User guides (new folder) |
| `SECURITY.md`, `CHANGELOG.md`, `LICENSE` | Release metadata |

## 10. Implementation tasks
1. Write the guides from the specification docs. Every code sample is extracted and executed in a doc-test suite.
2. Reconcile the specification with the implementation: every deviation recorded during P0–P11 is reflected in the docs.
3. Run the [release-checklist](../release/release-checklist.md).
4. Ask the user for approval to tag and publish.

## 11. Unit tests
Doc-snippet tests.

## 12. Integration tests
A fresh-install test: `composer create-project laravel/laravel` (each supported version), require the package from a path repository, publish, migrate on both engines, record, deliver to a local receiver, ingest an inbound webhook.

## 13. Failure tests
None new. The full suite must be green.

## 14. Security considerations
`SECURITY.md` with a private disclosure channel (the user supplies the contact). Never publish secrets or internal hostnames in the examples.

## 15. Dependencies on other phases
P11.

## 16. Deliverables
The release candidate, and then (after approval) v1.0.0.

## 17. Acceptance criteria
The checklist is complete. The fresh-install test is green on the matrix. The docs match the behavior.

## 18. Definition of Done
Tag pushed and Packagist updated **with user approval**. Report written.

## 19. Known risks
Laravel or PHP releases during the release window. Re-run the matrix before tagging.

## 20. AI-agent execution instructions
Never push tags, publish packages or make the repository public without explicit user approval in the conversation. The documentation must not claim anything the tests do not prove.
