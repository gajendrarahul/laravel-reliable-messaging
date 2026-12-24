# Contributing

## Read first

1. [`docs/README.md`](docs/README.md): the documentation map and the precedence rules.
2. [`docs/implementation/agent-handoff.md`](docs/implementation/agent-handoff.md): how work is done, phase by phase. It applies to people and AI agents alike.
3. [`docs/architecture/dependency-rules.md`](docs/architecture/dependency-rules.md): the layer rules that CI enforces.

## Rules

- Work happens in the phases of [`docs/implementation/master-roadmap.md`](docs/implementation/master-roadmap.md). Do not build ahead of the current phase.
- Engine-specific SQL lives only in `src/Infrastructure/Database`. Every database test runs on PostgreSQL and MySQL.
- No new production dependency without an ADR approved by the maintainer.
- When the documentation is wrong or silent, record it in [`docs/architecture/consistency-review.md`](docs/architecture/consistency-review.md) or [`docs/architecture/open-decisions.md`](docs/architecture/open-decisions.md). Never diverge silently.

## Before you open a pull request

```bash
composer ci
docker compose -f docker-compose.test.yml up -d --wait
LRM_TEST_DATABASES=pgsql15,pgsql16,pgsql17,pgsql18,mysql84,mysql9 composer test
```

Update [`CHANGELOG.md`](CHANGELOG.md) under "Unreleased".

## Security

Do not report vulnerabilities in public issues. The private reporting channel will be defined before the first release (docs/release/release-checklist.md).
