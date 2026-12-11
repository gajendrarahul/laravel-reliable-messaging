# ADR-018: SSRF protection through resolution-time IP validation and connection pinning

| Field | Value |
|---|---|
| Number | ADR-018 |
| Title | SSRF protection through resolution-time IP validation and connection pinning |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Tenants configure endpoint URLs, which can target internal services, cloud metadata, or hostnames that rebind.

## Problem statement

How can LRM make sure outbound requests only reach permitted public destinations?

## Options considered

- A. Validate every resolved IP at send time against a non-removable blocklist, pin the connection to the validated IPs, never follow redirects, restrict ports and schemes
- B. Validate the URL and hostname only at save time
- C. Rely on network egress controls only

## Decision

Option A, plus save-time validation for usability, an `on_stats` confirmation of the connected IP, operator allowlists that can never include metadata addresses, and a WARNING when a proxy makes pinning impossible.

## Detailed technical reasoning

Save-time checks are defeated by DNS changes. Checking at send time without pinning is defeated by rebinding between the check and the connection. `CURLOPT_RESOLVE` makes curl use exactly the validated addresses while keeping SNI and certificate validation on the hostname. Blocking if *any* resolved address is private defeats mixed-record attacks. Redirect refusal removes the redirect-to-internal vector. Egress firewalls are recommended in addition, but a library cannot assume them.

## Advantages

- Closes the known SSRF vectors at the application layer

## Disadvantages

- Legitimate internal receivers need explicit allowlisting
- Depends on the curl handler

## Operational consequences

`ext-curl` is required. Allowlists are visible in health.

## Security implications

This is the primary control against SSRF.

## Database implications

None.

## Alternatives rejected

- Save-time only
- Network-only

## Related ADRs

- ADR-013
- ADR-010
