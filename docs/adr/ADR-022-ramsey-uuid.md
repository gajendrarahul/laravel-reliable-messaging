# ADR-022: Use `ramsey/uuid` for UUIDv7 generation

- **Status:** Accepted (approved by the user, 2026-12-11)
- **Context:** LRM needs time-ordered UUIDv7 identifiers (technology decision D5). None of the `illuminate/*` components it requires depends on a UUID library (consistency-review I-02).
- **Decision:** Add `ramsey/uuid: ^4.7` to `require`. It is used only behind the `IdGenerator` contract, in `RamseyIdGenerator`.
- **Alternative rejected:** an in-house generator on `random_bytes()`. It avoids a dependency, but LRM would own RFC 9562 correctness and monotonicity.
- **Consequences:** Hosts download nothing new, because `laravel/framework` already requires `ramsey/uuid`. Replacing the library means writing one new `IdGenerator`.
