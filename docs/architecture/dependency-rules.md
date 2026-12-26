# Dependency Rules

## Layers

| Layer | Namespaces | May depend on | Must not depend on |
|---|---|---|---|
| **Domain** | `Domain\*` | PHP standard library, other `Domain\*` | Laravel (`Illuminate\*`), Eloquent, PDO, Guzzle/PSR-18, Redis, Artisan, `Infrastructure\*`, `Application\*`, `Laravel\*` |
| **Contracts** | `Contracts\*`, `Events\*` | `Domain\*` | Everything else |
| **Application** | `Application\*` | `Contracts\*`, `Domain\*`, `Events\*`, PSR-3 `LoggerInterface` | any `Illuminate\*` class (events go through the `EventPublisher` contract, transactions through `TransactionRunner`), `Infrastructure\*`, `Laravel\*`, SQL strings |
| **Infrastructure** | `Infrastructure\*` | Everything above, plus `Illuminate\Database\*` (query builder, Connection), `Illuminate\Contracts\Encryption\*`, Guzzle and the PSR-7 interfaces it brings (`Psr\Http\*`), `Illuminate\Redis\*` | `Laravel\*`, `Application\*` (except implementing its contracts) |
| **Integration** | `Laravel\*`, `Testing\*` | Everything | n/a |

"Core domain must not depend on HTTP clients, Redis, Artisan, Eloquent or database-specific SQL" (brief §7) is enforced at two levels: the Domain layer depends on nothing external at all, and the Application layer depends only on contracts.

## Component dependency diagram

```mermaid
flowchart TB
    subgraph Integration
        SP["Laravel Integration<br/>(ServiceProvider, Facade, MessagingManager, InboxController)"]
        Console["Console"]
        Testing["Testing"]
    end
    subgraph Application
        Dispatcher["Dispatcher"]
        Pipeline["Delivery Pipeline"]
        AppSvc["Recording / Planning / DeadLetter / Inbox services"]
        ObsApp["Observability (app)"]
    end
    subgraph Contracts
        C["Contracts + Events"]
    end
    subgraph Domain
        Shared["Core Domain"]
        Msg["Messages"]
        Del["Deliveries"]
        Inb["Inbox"]
        Ten["Tenancy (values)"]
        Ret["Retry"]
        CBd["Circuit Breaker (state machine)"]
        SecD["Security (policies)"]
    end
    subgraph Infrastructure
        DB["Database + Repositories"]
        Claim["Database Claiming"]
        Http["HTTP Transport"]
        SecI["Security (signer, verifier, SSRF, cipher)"]
        Ser["Serialization"]
        TenI["Tenancy (resolvers)"]
        CBi["Circuit Breaker (DB)"]
        ObsI["Observability (adapters)"]
    end

    SP --> Application
    SP --> Infrastructure
    Console --> Application
    Testing --> Contracts
    Application --> C
    Application --> Domain
    C --> Domain
    Infrastructure --> C
    Infrastructure --> Domain
    Msg --> Shared
    Del --> Shared
    Inb --> Shared
    Ret --> Shared
    CBd --> Shared
    SecD --> Shared
    Ten --> Shared
```

Arrows point from the dependent to the dependency. There are no arrows from Domain or Contracts to Application or Infrastructure.

## Enforcement

1. **deptrac** (`deptrac.yaml`, P0) defines the five layers above. CI fails on any violation.
2. **PHPStan custom rule** (P0): forbids the string literals `FOR UPDATE`, `SKIP LOCKED`, `ON CONFLICT`, `ON DUPLICATE KEY` and `UTC_TIMESTAMP` outside `Infrastructure\Database\*`.
3. **Architecture test** (PHPUnit, P0): reflection over `src/Domain` asserts no `use Illuminate\` statements, and the same holds for `src/Application`. Helpers such as `Str` are replaced by small Domain utilities.
4. **Composer:** `require` contains only `php`, `illuminate/*` components, `guzzlehttp/guzzle`, `guzzlehttp/psr7` and `psr/http-message` (ADR-023, Infrastructure only), `psr/log`, `ramsey/uuid` (ADR-022, Infrastructure only). Adding a production dependency needs an ADR.

## Interface admission rule

A new interface is created only if at least one of these is true: (a) there are ≥ 2 production implementations (for example claim strategies), (b) the host must provide the implementation (tenancy, processors), (c) it isolates a non-deterministic or external effect for tests (clock, random, DNS, transport). Otherwise use a final class. The list in [contracts](../api/contracts.md) was checked against this rule.
