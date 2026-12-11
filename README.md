# Laravel Reliable Messaging

`gajendrarahul/laravel-reliable-messaging`: a transactional outbox and inbox for Laravel. It delivers webhooks over HTTP at least once, with leases, retries, dead letters, circuit breakers and multi-tenancy, on PostgreSQL and MySQL.

> **Status: Phase 6 (retries and dead letters).** `Messaging::record()` stores a message, and one delivery per subscribed endpoint, in the same transaction as your business data. Workers send those deliveries as signed webhooks over HTTPS, retry failures with backoff, and record every attempt. Deliveries that are given up on can be inspected, replayed or discarded.
>
> **Do not use it in an application yet.** The protection against requests to internal addresses (SSRF) is an interim version, and the circuit breaker is still to come.

## Requirements (targets for v1)

| | Supported |
|---|---|
| PHP | 8.3, 8.4, 8.5 |
| Laravel | 12, 13 |
| PostgreSQL | 15–18 |
| MySQL | 8.4 LTS, 9.x |

See [`docs/release/compatibility-matrix.md`](docs/release/compatibility-matrix.md) for what has actually been verified.

## Documentation

Start at [`docs/README.md`](docs/README.md). AI coding agents must read [`docs/implementation/agent-handoff.md`](docs/implementation/agent-handoff.md) before changing anything.

## Development

```bash
composer install
composer ci                 # Pint, PHPStan level 9, deptrac, PHPUnit

# Integration tests against real databases
docker compose -f docker-compose.test.yml up -d --wait
LRM_TEST_DATABASES=pgsql15,pgsql18,mysql84,mysql9 LRM_TEST_REDIS_PORT=63790 LRM_TEST_TOXIPROXY_PORT=8474 composer test
```

| Script | Runs |
|---|---|
| `composer test` | every PHPUnit suite |
| `composer test:unit` | Unit and Architecture suites |
| `composer test:integration` | Integration suite |
| `composer analyse` | PHPStan (level 9, Larastan, custom rules) |
| `composer deptrac` | layer rules |
| `composer format` | Pint (fix) |
| `composer mutation` | Infection on `src/Domain` (needs pcov or Xdebug) |

## License

Not decided yet (OD-02). See [LICENSE](LICENSE).
