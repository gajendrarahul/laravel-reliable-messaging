# Versioning Policy

LRM follows **Semantic Versioning 2.0.0**.

## What is covered

| Surface | Covered by semver |
|---|---|
| Facade methods, public contracts, value objects, exceptions, event classes and documented fields, Artisan command names, options and exit codes, config keys and their meaning, HTTP wire format (headers, envelope, signature scheme), inbox HTTP responses | **Yes** |
| Classes marked `@internal`, SQL, table and column layout (beyond being additive), log message wording, metric **values** | No |
| Metric names and labels | Yes (renames are breaking) |
| Default config values | Changing a default that affects behavior (retry, timeouts, retention) is **minor** with a CHANGELOG notice. Changing a security default to be less strict is **major**. |

## Release types

| Type | Examples |
|---|---|
| Patch (1.0.x) | Bug fixes without API change, documentation, new certified database versions |
| Minor (1.x.0) | New optional features, new config keys with backward-compatible defaults, additive migrations, new events or fields, adding a newly released Laravel or PHP version, **deprecating** support for an EOL Laravel or PHP version |
| Major (x.0.0) | Removing or renaming public API, wire-format changes, dropping a Laravel, PHP or database version, schema changes that require a non-additive migration |

## Support windows

- The latest minor of the current major gets bug and security fixes.
- The previous major gets security fixes for 6 months after the new major is released.
- Framework and PHP support follows upstream: a version that reaches upstream security EOL is **deprecated** in the next minor and removed in the next major (Laravel 11 was dropped before 1.0, so no deprecation period applied, ACR-001).

## Migrations across versions

Additive migrations are published with each minor. Hosts must publish and run them (`vendor:publish --tag=reliable-messaging-migrations` again, followed by `migrate`, or the tenant migrations in separate mode). The `UPGRADE.md` notes list required migrations per version. In 1.0 the capability check refuses to start workers when the claim indexes are missing, and `messaging:health` reports missing tables. A check of the schema version is needed only once a later minor adds a migration.

## Wire-format stability

The envelope and headers are frozen for 1.x. New envelope fields can be added (receivers must ignore unknown fields, which is documented in the receiver guide), but none are removed or renamed. A new signature version (`v2,`) would be added alongside `v1` and never replace it within a major version.
