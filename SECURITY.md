# Security policy

## Reporting a vulnerability

Please report vulnerabilities privately, not in a public issue.

**Contact: not set yet.** The maintainer must name a private channel here before the first release.

Include the affected version or commit, what an attacker can do, and the steps to reproduce it.

## Supported versions

There is no release yet. After 1.0.0, the latest minor of the current major gets security fixes, and the previous major gets them for 6 months after a new major ([versioning policy](docs/release/versioning-policy.md)).

## What the package protects

Endpoint URLs are treated as untrusted (SSRF protection), webhooks are signed and verified, and secrets are encrypted at rest. The [threat model](docs/security/threat-model.md) says what is covered and what is left to the application.
