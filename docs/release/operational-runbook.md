# Operational Runbook

## 1. Deployment

| Item | Recommendation |
|---|---|
| Workers | Supervisor/systemd/Kubernetes Deployment running `php artisan outbox:work` and `php artisan inbox:work` (if the inbox is used). Start with 2 of each per environment, for redundancy. |
| Graceful stop | `stopsignal=TERM`, `stopwaitsecs ≥ connect + timeout + 10` (30 s with the defaults). For the inbox: ≥ `inbox.lease_seconds` or accept recovery. |
| Restarts | Run with `--max-time=3600 --memory=256` so processes recycle and pick up new code. On deploy, restart workers **after** migrations. |
| Scheduler | `outbox:recover-expired` every minute (`withoutOverlapping()`); `outbox:prune` and `inbox:prune` hourly; `messaging:health` per your monitoring cadence; `outbox:status --metrics` every 30 s if metrics are used |
| Database | Connect workers to the **primary**. MySQL: `binlog_format=ROW`. PostgreSQL: consider `fillfactor=80` and aggressive autovacuum on `outbox_deliveries` and `inbox_messages`. |
| Connections | `max_connections ≥ web + workers × (1 shared, or up to max_open_tenant_connections separate) + headroom` |
| Separate tenancy | Tenants are returned from `tenants()` only after migration. Shard large fleets with `--tenant-shard=K/N`. |
| Clocks | NTP on all nodes (inbox replay window, health skew check) |

## 2. Alerts and first responses

| Alert | Check | Likely causes | Action |
|---|---|---|---|
| Backlog age high | `outbox:status --all-tenants` | Too few workers, workers down, a slow endpoint occupying workers, database slowness | Scale workers. Check the worker logs. Lower timeouts for the slow endpoint. Check DB load. |
| Expired leases piling up | Health `outbox.expired_leases` | No workers and no scheduled recovery | Start workers or the scheduler. Run `outbox:recover-expired --all-tenants` manually. |
| Dead letters increasing | `outbox:status`, `Messaging::deadLetters()` | Endpoint broken (4xx/401), secret mismatch, SSRF block, decrypt failure | Group by failure code (below). Fix the cause, then replay. |
| Circuit open | Health or the event | Endpoint outage | Usually wait. Contact the endpoint owner. The deliveries are deferred, not lost. After 7 days without an attempt they become dead letters (`deferral_expired`): replay them once the endpoint is back. |
| Stale results discarded | Metric | Lease too short, batch too large | Lower `--batch` or raise `delivery.lease_seconds` |
| Capability refused (exit 3) | Worker logs | Wrong database (replica), MariaDB, old MySQL, missing index | Point to the primary. Run the migrations. Upgrade the server. |
| Inbox 401 spike | `messaging_inbox_requests_total{result="rejected_signature"}` | Sender secret rotated, clock skew, attack | Compare the secrets. Check NTP. Rate-limit. |

## 3. Dead-letter triage by failure code

| Code(s) | Meaning | Fix before replay |
|---|---|---|
| `http_4xx_*`, `http_400/404/410/422` | The receiver rejects the payload or the URL | Correct the endpoint URL or coordinate with the receiver. Replay only if the receiver changed. |
| `http_401/403` | Signature or identity rejected | Confirm the receiver has the current secret. Rotate if needed. |
| `ssrf_blocked_ip/port` | The URL resolves to a forbidden destination | Fix the URL. Allowlist only if it is a legitimate internal receiver (security review). |
| `tls_certificate_invalid` | Receiver certificate problem | The receiver fixes the certificate. Never disable verification. |
| `secret_decrypt_failed` | APP_KEY changed without `APP_PREVIOUS_KEYS` | Restore the old key into `APP_PREVIOUS_KEYS`, or rotate the endpoint secret. |
| `redirect_not_followed` | The endpoint URL redirects | Update the URL to the final location. |
| Transient codes after max attempts | Long outage | Confirm the endpoint is healthy, then replay with `--spread`. |

Replay example: `php artisan outbox:retry-dead-letters --tenant=acme --endpoint=erp --since="2026-12-10" --reason="ERP restored after INC-123" --spread=300`

### Replaying a large backlog

Everything replayed is due at once unless you say otherwise, and a receiver that has just recovered can fall over again.

1. Fix the cause first, and check the receiver answers.
2. Look before changing anything: add `--dry-run`.
3. Replay a few (`--limit=10`) and watch them succeed. The command asks "Replay them?" and the default is no; answer yes, or add `--force` in a script.
4. Replay the rest with `--spread`, long enough for the receiver. For example 10,000 deliveries with `--spread=1000` is about 10 a second.
5. Repeat until nothing matches: one run takes at most 10,000.

If a run is interrupted, run it again. Each batch of 100 is either replayed completely or not at all.

## 4. Procedures

### 4.1 Rotate an endpoint secret
`Messaging::endpoints()->rotateSecret($tenant, $id, actor: 'ops:alice', overlapSeconds: 86400)`. Give the new secret to the receiver. Both signatures are sent for 24 h.

### 4.2 Rotate APP_KEY
Move the old key into `APP_PREVIOUS_KEYS` **before** switching. Keep it there until every endpoint has been rotated or re-saved (v1.0 has no bulk re-encryption). Health `secrets.decryptable` confirms it.

### 4.3 Drain before maintenance
Stop the producers or accept a backlog. Run `outbox:status` until pending is 0 (deferred items can remain while circuits are open). Stop the workers with SIGTERM.

### 4.4 Database failover
Workers reconnect automatically. After failover, run `outbox:recover-expired --all-tenants` to speed up recovery. With asynchronous replication, deliveries committed only on the old primary are lost **together with** their business data (consistent).

### 4.5 Disable an endpoint temporarily
`Messaging::endpoints()->disable(...)`. Deliveries are deferred every 300 s and no attempts are consumed. Re-enable to resume. **After 7 days without an attempt (`delivery.max_deferral_seconds`) a delivery is dead-lettered** with `deferral_expired`; for a longer pause raise the limit first, or replay them afterwards. (Archiving cancels pending deliveries permanently.)

### 4.6 Tenant deprovisioning (separate mode)
Remove the tenant from `tenants()`. Wait until `outbox:status --tenant=X` shows 0 pending or accept cancellation. Then drop the database.

### 4.7 Recovering from a bad deploy that crashed workers mid-flight
Nothing is lost. Leases expire and recovery records `abandoned` attempts. Receivers may see duplicates (expected). Watch the dead letters, because a crash loop consumes attempts.

## 5. Capacity planning

Measure with the [performance-testing](../testing/performance-testing.md) harness on your hardware. Rules of thumb are deliberately **not** given until baselines exist (no invented numbers). The inputs are: messages per second × average fan-out = deliveries per second; deliveries per second × average endpoint latency = the worker concurrency needed (sequential workers, OD-09).
