# Security Overview

## Security controls summary

| Control | Direction | Default | Document |
|---|---|---|---|
| HMAC-SHA256 signatures (Standard Webhooks v1 format) | Out and in | Always on. It cannot be disabled. | [hmac-signatures](hmac-signatures.md) |
| Canonical signing string `id.timestamp.body` | Out and in | Always | same |
| Timestamp tolerance (±300 s) | In | On | [replay-protection](replay-protection.md) |
| Replay protection (durable id dedup) | In | On | same |
| Encrypted endpoint secrets (`Crypt`, AES-256) | Out | On | [secret-management](secret-management.md) |
| Secret rotation with an overlap window and dual signatures | Out | 24 h overlap | same |
| SSRF prevention (scheme, port, IP ranges, DNS pinning, no redirects) | Out | On | [ssrf-protection](ssrf-protection.md) |
| HTTPS only, certificate verification not disableable | Out | On | same |
| Request size limits | Out (256 KiB payload), in (1 MiB body) | On | [transport-contracts](../api/transport-contracts.md), [inbox-api](../api/inbox-api.md) |
| Response size limit (64 KiB read, 2 KiB stored) | Out | On | same |
| Redaction of secrets and signatures in logs, events, exceptions and attempt rows | Both | On | [secure-logging](secure-logging.md) |
| Tenant isolation | Both | On | [tenant-isolation](../tenancy/tenant-isolation.md) |
| Audit log of operator actions | Both | On | [dead-letter-management](../reliability/dead-letter-management.md) |

## Principles

1. **Secure defaults, explicit opt-outs, impossible footguns.** TLS verification and signature verification cannot be turned off. Insecure HTTP needs two flags (global and per endpoint) and makes `messaging:health` report WARNING.
2. **Never trust the unverified.** Inbound bodies are not parsed for routing or tenancy before verification (ACR-002).
3. **Least disclosure.** 401/404 bodies are generic. Events carry ids, not data. The envelope excludes the tenant id by default.
4. **Validate at the point of use.** URLs are validated when saved **and** again when sending (DNS can change).
5. **Constant-time comparisons** for every signature check (`hash_equals`).

## Trust boundaries

| Boundary | Untrusted side | Controls |
|---|---|---|
| Internet → inbox route | Sender | Size limit, content type, verification, replay window, dedup, rate limiting (host middleware) |
| LRM worker → Internet | Endpoint URL (tenant-controlled) and DNS | SSRF guard, pinning, no redirects, response limits, timeouts |
| Tenant → endpoint configuration | Tenant admins (via the host UI) | URL validation, port and scheme policy, timeout limits, audit |
| Host code → LRM | Payloads | Size and depth limits, JSON validation. Payloads are never interpreted. |
| Operator → commands | Operators with shell access | Tenant-scope requirements, confirmations, audit, dry-run |

The full analysis is in the [threat-model](threat-model.md).
