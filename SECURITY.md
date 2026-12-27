# Security policy

## Reporting a vulnerability

Please report vulnerabilities privately, not in a public issue.

Use GitHub's private vulnerability reporting: **[Report a vulnerability](https://github.com/gajendrarahul/laravel-reliable-messaging/security/advisories/new)**, also found under the repository's Security tab. You need a GitHub account. Only you and the maintainers can see the report, and the discussion stays there until a fix is published.

Include the affected version or commit, what an attacker can do, and the steps to reproduce it.

## Supported versions

Until 1.0.0, the newest release candidate gets security fixes. After it, the latest minor of the current major gets security fixes, and the previous major gets them for 6 months after a new major ([versioning policy](docs/release/versioning-policy.md)).

## What the package protects

Endpoint URLs are treated as untrusted (SSRF protection), webhooks are signed and verified, and secrets are encrypted at rest. The [threat model](docs/security/threat-model.md) says what is covered and what is left to the application.
