# #467 initially paused Paper clone acceptance runbook

**Status:** reviewed candidate; release handback confirmed by #482 and Core on 2026-12-04. Hosted CI and production acceptance pending.
**Candidate base:** `38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a`
**Purpose:** provide a sanitized sequence for final acceptance of the optional initial pause on Clone as Paper.

## Local contract evidence

Run the focused Laravel contracts with a disposable test environment and local synthetic fixtures:

```bash
LIDO_ENV_PATH=/tmp/stox467-candidate.env php artisan test --filter=V5PaperPortfolioFoundationTest
LIDO_ENV_PATH=/tmp/stox467-candidate.env php artisan test --filter=V5PaperPortfolioIntegratedAcceptanceTest
node --test tests/js/paperPortfolioV5.test.mjs
node --test tests/js/documentation-sync.test.mjs
```

The environment file must contain only a generated fake application key, SQLite `:memory:`, array cache, sync queue, and disabled telemetry exporters. Do not point these commands at a live environment or a persistent account database. `V5PaperPortfolioIntegratedAcceptanceTest` uses synthetic price bars and a synthetic completed Screener hit; its notification service is mocked. These fixtures establish application wiring and provenance only.

## Native Screener allocation acceptance

Run the native lock regression on the isolated MySQL 8.4 service from `.github/workflows/ci.yml`, or an independently approved disposable test runner with the same schema already migrated. From `app/`, use the runner's dedicated local TCP test connection:

```bash
APP_ENV=testing DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=lidoportfolio_ci DB_USERNAME=root DB_PASSWORD=root DB_URL= DB_SOCKET= php artisan test --filter=ScreenerVersionAllocationConcurrencyTest
```

Supply credentials only from that approved test runner's environment. The feature test fails closed unless Laravel reports actual `APP_ENV=testing`, MySQL 8.4 over `127.0.0.1` TCP with no Unix socket, a database name ending in `_test`, `_testing`, or `_ci`, matching `SELECT DATABASE()` identity, `REPEATABLE-READ`, and an InnoDB Screener table. The worker independently checks the inherited environment and database identity. It creates uniquely identified synthetic rows and removes only rows belonging to its own user, profile, Screener, and synthetic artifact. It does not create/drop databases, migrate schema, make external requests, or clear shared tables. Worker barriers and an exact Performance Schema wait observation (requester connection, blocker connection, Screener table, primary index, and row key) each have 15-second bounds; the worker process has a 35-second timeout and is stopped if it exceeds that bound.

The acceptance asserts that the worker's earlier consistent snapshot contains only version 1, the competing Laravel service paths serialize on the same InnoDB parent-row lock, versions 2 and 3 are each allocated once without collision, and the final mutable projection and immutable version rows have the expected normalized definitions, scope, and recomputed hashes. It then captures a synthetic published artifact version as an exact pinned dependency in version 4 and verifies the immutable scope/hash evidence without changing the current projection. SQLite runs skip this test by design; that result is not native concurrency evidence. Existing `V5PaperPortfolioIntegratedAcceptanceTest` separately exercises Paper clone dependency pinning and rollback behavior with synthetic SQLite fixtures.

## Acceptance checklist

### Exact candidate and release ownership

- [ ] Confirm the reviewed tree is the intended candidate on base `38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a`, with no unrelated diffs or evidence removed.
- [ ] Obtain explicit release-slot handback from the #482 owner before release work proceeds.
- [ ] Re-run required hosted checks on the exact commit and verify branch protection. Local SQLite acceptance is not the MySQL backend gate.

### API, state, and paused isolation

- [ ] Confirm omitted or false `initially_paused` preserves the existing active-on-create contract and evidence field.
- [ ] Confirm true returns a distinct PAPER profile with `simulation_state=paused` and `simulation_evidence.initial_simulation_state=paused`.
- [ ] Confirm an immediate post-commit processor/worker attempt returns paused and leaves checkpoint, simulated transactions, recommendations, and notification work unchanged.
- [ ] Confirm the profile remains paused through reload/retry until an explicit owner-initiated resume; verify normal pause/resume authorization and audit evidence.
- [ ] Verify that the source profile, its holdings, transactions, cash, Strategy bindings, and artifact versions remain unchanged.

### Runtime pins and clone semantics

- [ ] On an isolated acceptance fixture, verify the clone's Strategy resolves the exact immutable Screener dependency and runtime version after clone, version upgrade, and rollback. Do not accept a current/floating Screener substitution.
- [ ] Verify copied Screener schedules and Telegram delivery remain disabled, and Paper mode cannot submit broker orders.
- [ ] Confirm only the explicitly selected holdings are copied as independent opening positions; no historical trades/performance or source synchronization is introduced.
- [ ] Treat any deployed Strategy/Screener stub, fixture hit, or synthetic bar as a test limitation. Acceptance of production semantics requires evidence from the intended non-production runtime and its real pinned artifacts; do not infer rule correctness from these stubs.

### Deployment-specific semantic gates

- [ ] Before any deployment-specific acceptance, record the exact deployed commit SHA, worker/runtime version, artifact versions, and isolated Paper profile identity.
- [ ] Verify deployment configuration and queue/worker behavior through the approved release process; this runbook does not authorize production database/configuration access or live account activity.
- [ ] With an explicitly approved isolated acceptance target, verify the first processing boundary while paused, no checkpoint advancement or side effects, and safe behavior after explicit resume. Stop on any unexpected work and retain scrubbed evidence.
- [ ] Verify post-deploy SHA health through the existing release workflow. Do not manually deploy or bypass CI.

## Evidence boundaries

The focused tests prove request validation, persisted initial state, immediate processor no-op, the existing exact pin/rollback contract, and client payload wiring under synthetic SQLite fixtures. The native allocation test proves only its isolated InnoDB serialization contract when it passes on the approved MySQL 8.4 runner; a local SQLite skip does not establish that result. Neither suite establishes production worker isolation, production artifact semantics, provider behavior, or deployment configuration. Those remain release gates.
