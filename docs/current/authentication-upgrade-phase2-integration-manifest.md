# #418 Phase 2 selective reconciliation manifest

> Combined release note: the current #418 candidate includes four additive
> migrations: `google_identities`, `google_oidc_challenges`,
> `auth_transition_generations`, and `auth_remember_credentials`. Exact-candidate
> migration gates and current backup/recovery evidence remain release prerequisites.

Reconciliation date: 2026-11-28. Authoritative target base: `8ddd82ce7c033837867f37f314a2af4b72ff1a02`. Phase 2 source: `/home/nitty/stox-auth-418-google-20261126` at `c32569c9256db3089881e39bfa8e12252ce86ace`, with uncommitted changes. Source was read only. No source checkout, PR #420, remote, master, or other worktree was changed.

## Reconciliation method

Used the source working-tree diff and its integration inventory as change evidence, then applied only the listed authentication/Google changes to the exact target HEAD. Target-side Phase 1 and later master implementations remain authoritative where overlapping (notably role guards, portfolio ownership, strict session CSRF, and existing test/harness updates). Source `.env.example`, unrelated documentation and product changes were excluded. The source's five browser journeys were retained and expanded in the target suite; supplied evidence is `/home/nitty/stox-auth-418-google-host-browser-0543-successor.log` (5/5 passed on source; target combined run remains a supervisor gate).

## Integrated source contributions

- Google identity challenge/link/unlink controller and OIDC verifier, disabled-by-default config and `.env.example` defaults, unique identity/challenge migrations, profile settings component, backend/unit/UI tests.
- Transition generation service/middleware/migration, selector-aware cookie routing and frontend transition state, plus selective changes to native auth, CSRF bootstrap, login/logout, Google login and account context.
- Route bootstrap, admin/investor session selection, portfolio resolution exemptions limited to auth transition/identity routes, auth audit and API/static documentation updates.
- Expanded feature test adapter and five real-cookie browser journeys for independent role sessions, portfolio ownership, logout, superseded Google login and late cookie delivery. Tests use disposable SQLite/synthetic users/fake verifier only.

## Contract preserved during reconciliation

`GET /api/auth/me` without `X-Stox-Session-Selector` preserves the legacy/native `200 {"user":null}` guest contract and existing authenticated payloads. A valid, current versioned selector opts the caller into strict transition semantics: unauthenticated or role-mismatched probes return `401` with `user:null`. `X-Stox-Auth-Context` alone is not an opt-in because Phase 1 already sends it. The selector and context headers only route session lookup; neither creates identity, bypasses role checks, or falls back across account/role cookies. No-selector clients retain legacy logout behavior; modern browser logout includes the selector and verifies the investor session is ended while the admin session survives.

## Exact-base validation and remaining gates

- `OTEL_SDK_DISABLED=true APP_KEY=<synthetic> php artisan test --filter='AuthSessionContextTest|AuthSessionTest|AuthCsrfLoginTest|PortfolioMiddlewareTest|GoogleIdentityTest|GoogleOidcVerifierTest|GoogleIdentityCsrfTest'`: **58 passed / 335 assertions**. The first attempt without a test key failed because the test environment had no application key; rerun used a disposable synthetic key.
- `npm run typecheck`: passed. Focused Vitest: **3 files / 12 tests passed**.
- `php scripts/verify-migration-portability.php`: **209 migrations passed**.
- `npm run docs:static:check`: passed (54 topics).
- `npx playwright test tests/e2e/auth-context-live.spec.js --list`: parsed all **5** retained journeys. The exact-target combined browser run remains with the supervisor; the supplied source run log records **5/5 passed** before reconciliation.
- `git diff --check`: passed.

Google remains disabled outside isolated fake-provider tests. No production environment, data, services, configuration, secrets, real accounts, trading action or provider call was used. No push, PR, deploy, or remote/master update was performed. Supervisor must independently review and run the combined exact-target browser verification and applicable hosted CI gates before considering acceptance.

## Release-readiness and offline cache review — candidate `5ca3f769b4fbb35d8453187ac266716e83990bb9`

- Corrected the release runbook's obsolete no-migration statement. Its application
  rollback now explicitly retains the additive schema and data; it does not run
  `down` migrations or restore a database.
- The supplied current-host allowlisted metadata is: cache driver `database`,
  session driver `database`, cache table `cache`, configured `lock_table` null.
  These values establish configured metadata only. They do not establish live
  table existence/accessibility, a framework-default lock table, or shared values
  and atomic locks across workers. The repository's configured `failover` store
  is not the default and is not evidence of an application fallback.
- Offline code review found Google challenge state stored in
  `google_oidc_challenges` and claimed by a conditional atomic database delete;
  auth transition generations also use the database. Google JWKS use the Laravel
  cache API (`remember`/`forget`), whose effective driver metadata is database.
  Other app services use default cache values and locks. No reviewed code or
  synthetic tests establish production cross-worker cache behavior or live cache
  table/lock-table status. The reviewed feature tests model concurrent challenge
  claims against the test database; they are not production cache tests.
- AUD-009's provider weekly whole-VPS backup schedule and historical owner
  acceptance remain historical evidence only. They are not current StoX database
  backup evidence and do not prove recovery of the pre-migration database.
  Required before migration release: supervisor obtains current, authorized,
  non-secret evidence of the database recovery mechanism and coverage. Do not
  create a backup or query production as part of this review.
- Safe, non-mutating follow-up: supervisor/operator supplies allowlisted runtime
  configuration metadata and read-only platform evidence for database/cache table
  readiness and worker topology, without credentials, raw environment dumps, or
  production queries by this reviewer. If policy permits a later operator-led
  check, record only approved metadata and worker/cache capability results; do
  not run a live auth/cache probe. If cross-worker atomic locks/shared values
  cannot be evidenced safely, treat that as a genuine deployment blocker and
  keep Google disabled. Google remains disabled by default.
- Safe-account acceptance remains required after exact-SHA hosted gates,
  prerequisites, deployment, and health verification. Use designated safe
  investor/admin accounts; verify tab-local portfolio selection, role boundaries,
  simultaneous independent contexts, and independent logout. Exercise reads only
  unless a reversible fixture write has explicit approval. Do not use customer
  identities or connect a real broker.
- Exact-candidate browser acceptance and hosted CI remain supervisor gates; prior
  candidate checks cited above do not satisfy them.

## Combined acceptance follow-up — 2026-11-28

- Corrected the real-cookie remember-token browser assertion to clear every session alias before probing. The modern selector must get `401` / `user:null` after remember-token revocation, and the protected portfolio route must get `401`; the independent investor identity stays authenticated. Headerless guest `/api/auth/me` remains `200` / `user:null`.
- Focused auth/Google PHPUnit: **38 passed / 281 assertions**. Kite callback PHPUnit: **10 passed / 41 assertions**. Static docs contract: **54 topics current**. `git diff --check`: passed.
- Real-cookie Playwright was attempted using isolated SQLite and synthetic fixtures. The harness could not bind its PHP server on ports 8001 or 8128; no browser assertions ran. Do not count this as browser acceptance.
- Legacy-to-versioned replay remains open: current versioned logout invalidates its selected alias but leaves an already-issued canonical legacy session and recaller usable by headerless requests if their captured cookies are replayed. A response-side cookie deletion cannot revoke a copied credential. Laravel's account-wide `remember_token` rotation would disturb other devices. The secure per-device token-store migration and required replay tests are specified in `authentication-upgrade-phase2.md`; no silent claim of acceptance is made.
- Transition generation rows remain intentionally unpruned. Safe expiry needs an authenticated expiring namespace lease and tests proving old credentials cannot become valid after row pruning; current IP rate limiting does not bound persistent row growth.
- Google OIDC was reviewed with fake verifier/challenge tests only and remains disabled. Kite callback tests prove state expiry/tamper/replay handling and initiating-owner binding without live provider calls.

## Pre-remediation security assessment — 2026-11-28 (superseded in part below)

At the time of this assessment, two gaps were identified: replay of a pre-upgrade canonical legacy remember cookie and unbounded transition generation rows. The later remediation below closes the namespace retention gap, while the legacy recaller issue remains open. The supplied independent host browser evidence reported all five journeys passing, but predates the lease change and is not acceptance evidence for it.

## Independent replay and lease remediation — 2026-11-28

Implemented the approved server-authenticated namespace lease in this checkout. Selectors now use `v2.<namespace>.<expiry>.<role-bound-HMAC>.<generation>`. The HMAC binds the role, namespace, and Unix expiry using the application key. Transition tickets carry the same expiry and signature and are checked on login, logout, Google challenge/login, session stamping, and selected-session middleware. Session stamps are checked against the matching role row and lease expiry on every stateful request. A valid lease is limited to 401 days, one day beyond Laravel's 400-day remember recaller lifetime; expired leases fail closed and require a new transition/sign-in.

Session and recaller cookie aliases include a hash of both namespace and lease expiry. Therefore, after expiry cleanup, recreating the same client-supplied namespace with a new lease cannot route an old session cookie or copied recaller to the new generation. Generation advancement and activation remain transactional and row-locked. New transition issuance deletes rows only when their lease expired more than one day earlier, preserving the maximum issued recaller lifetime plus a cleanup grace. The endpoint retains its 20-per-minute-per-IP limiter. Cleanup is opportunistic on this bounded issuance path; it does not add or alter a production scheduled job or configuration.

Frontend requests now persist the per-role lease, send v2 selectors, and include the lease fields in auth transition tickets. Transition issuance deliberately omits an expired selector so it can establish a fresh lease; other calls continue sending the expired selector and are rejected instead of falling back to a canonical session. Headerless native clients retain their legacy API contract. Admin and investor lease signatures/state remain role-separated; device namespaces remain independently generated per browser storage.

Synthetic regression coverage proves expired selectors fail, expired rows are pruned, the same namespace can be recreated at generation 1 with a different lease, and captured pre-prune session and recaller cookies cannot authenticate under the recreated lease. Existing role cookie and remember-token separation tests continue to pass. The browser harness was migrated to selector v2, but it was not run in this checkout; the supplied 5/5 host browser log predates this lease change and is not acceptance evidence for it.

The indistinguishable pre-upgrade canonical legacy remember recaller remains a separate unresolved protocol/product limit. Its payload contains the account-wide `remember_token`, with no device or role namespace. Selectively revoking a captured legacy recaller while preserving another device is not possible with the existing format. This remediation does not rotate that shared token, silently retire all devices, or claim old legacy recaller replay is prevented. The legacy cookie remains supported for headerless clients pending the separately escalated owner decision; full replay closure is blocked on that decision and a compatible rollout policy.

### Remediation verification

- Focused synthetic PHPUnit: **67 passed / 396 assertions** across auth session context, auth session, auth CSRF/login, portfolio middleware, Google identity, and Kite callback suites, using the pre-existing disposable SQLite `:memory:` environment and fake application key. No provider was called.
- `php scripts/verify-migration-portability.php`: **209 migrations passed**.
- Focused frontend Vitest: **4 files / 14 tests passed**, including lease storage, role separation, and expired-selector behavior; `npm run typecheck` passed; static docs check passed (**54 topics**).
- `node --check tests/e2e/auth-context-live.spec.js` passed. Browser execution was not attempted; supervisor controls the host retest and review.
- Required still-open evidence: fresh supervisor-controlled five-journey browser run on this exact harness, hosted MySQL backend CI, and the product decision/compatible treatment for captured pre-upgrade shared legacy recallers. Google remains disabled by default.

### ACTION REQUIRED FROM YOU

- Decide the separately escalated policy for pre-upgrade shared remember cookies. Until then, old legacy recaller replay cannot be claimed prevented without silently logging out all devices.
- Supervisor: review this implementation and run the updated browser harness on the controlled host; the existing 5/5 browser evidence predates these changes.

### Legacy remember-token limit (decision required)

Laravel's existing recaller format is `user-id|remember_token|password-hash-HMAC`. The current implementation and feature assertions in `AuthSessionContextTest` confirm the token is a single `portfolio_users.remember_token`, while the HMAC binds the password hash and app key. The payload has no device identifier or per-device selector. Therefore two devices holding the same account recaller are indistinguishable to the server. A per-device revocation table cannot revoke only one already-issued legacy recaller: either the shared account token remains accepted (replay remains possible), or rotating it invalidates all devices. Cookie expiration only edits the current jar and cannot revoke a copied cookie. This is a proven protocol limitation, not a safe behavior that can be patched by adding a response header.

The smallest owner decision is whether to authorize a staged breaking retirement of legacy remember cookies for accounts that opt into versioned auth (all existing legacy recaller cookies for that account stop working), or to retain legacy replay compatibility and explicitly accept this residual risk. Until decided, preserve the existing legacy contract and do not claim old-recaller replay acceptance. Any new per-device token store would protect newly issued versioned remember credentials, but cannot selectively invalidate existing legacy credentials; deploy/rollback must account for mixed application versions and avoid silently switching native clients to a different recaller format.

### Transition-row retention (assessment before lease remediation)

At the time of this review, transition records could not safely be age-pruned because deleting a namespace and accepting the same client-chosen ID could recreate generation 1. The approved lease protocol and its implementation are recorded in **Independent replay and lease remediation** below. Google challenges retain their existing five-minute expiry and opportunistic pruning; Google remains disabled by default.

### Verification evidence and release/rollback

- Existing synthetic tests cover role/context isolation, concurrent transition supersession, versioned recaller generation separation, native headerless login/logout, fake OIDC linking, and Kite owner/state binding. They do **not** prove canonical legacy recaller replay is prevented or transition namespace expiry is safe. The targeted PHPUnit run in this worktree passed **50 tests / 334 assertions** across auth context, CSRF login, Google identity/verifier/CSRF, and Kite callback suites using the pre-existing `/tmp/stox418-phase2-test.env` and installed PHPUnit. No dependency install occurred. `php artisan test` was not available in the default environment; direct PHPUnit execution passed.
- The independent host log `/home/nitty/stox-auth-418-integration-browser-1043-successor.log` records **5/5** Playwright journeys passing on its host. This worktree did not rerun them; local blocked binds are not pass evidence.
- Before release, add synthetic old-cookie replay tests for both captured legacy session and recaller, including same-account second-device survival and admin/investor isolation; add expired/pruned namespace replay and same-ID recreation tests; then rerun migration portability, static docs, focused SQLite suites, hosted MySQL CI, and supervisor-controlled host browser journeys.
- Rollback must retain additive auth migrations and legacy columns/tokens. Do not drop token/lease data during rollback. If a future breaking remember-token retirement is approved, feature rollout must be staged and rollback must not re-enable revoked legacy recaller acceptance without an explicit risk decision. No production data/config/jobs were changed.

### ACTION REQUIRED AT THAT TIME

- Decide whether to revoke all existing legacy remember cookies for an account when it first moves to versioned auth, accepting cross-device logout, or retain legacy replay compatibility. This blocks a truthful per-device legacy-replay guarantee because the current cookie contains no device identity.
- Approve the server-authenticated expiring namespace lease protocol before any bounded transition-row pruning is implemented. The current client-selected namespace cannot safely be pruned and recreated.
- Keep release acceptance open until the listed synthetic replay/expiry regressions and required host/CI gates pass. Google stays disabled by default.

This manifest lists the integrated candidate set, not a release-ready result. The above open security/browser gates remain for the supervisor to resolve before integration acceptance.

## Approved legacy remember-cookie migration — 2026-11-28

This section supersedes the earlier unresolved legacy-recaller decision. Frozen baseline: [`authentication-upgrade-v1.md`](../specs/authentication-upgrade-v1.md) at `e9a44058`; repository/VPS rules and the prior manifest were reviewed. Previous worker evidence was read from `/home/nitty/stox-auth-418-integration-1243.log`; it reported the signed 401-day lease implementation but left inactivity cleanup and legacy remember replay unresolved. Owner approval is [epic comment 7235953568](https://github.com/lido-alexion/LidoPortfolio/issues/418#issuecomment-7235953568): staged one-time retirement, device-specific credentials, preserve unrelated active sessions, allow remembered devices to reauthenticate, and no production migration authorization.

### Implementation

- Added `auth_remember_credentials`, a per-device store with random selector, hashed secret, user/role binding, session binding, creation/use/expiry timestamps, and revocation state. `ContextualSessionGuard` issues `d1` recallers without writing new account-wide tokens. A recaller is consumed with compare-and-set secret rotation; replay and simultaneous reuse of the same old secret fail. Logout revokes the selected device credential. Existing session-management revocation paths revoke remember credentials bound to removed sessions; password-reset/session-wide invalidation revokes all device recallers.
- Added durable account retirement markers. The first successful versioned login or logout rotates the shared legacy `remember_token` once and marks the account migrated. Existing recallers are thereby rejected, and the upgraded guard will not accept legacy-format recallers reissued by a rollback build. Other remembered devices may need one reauthentication. Other active session rows remain valid. The exact canonical session presented by the migrating browser is tombstoned and deleted; the tombstone blocks headerless replay while preserving the legacy `GET /api/auth/me` guest response (`200 {"user":null}`).
- Migration writes are transactional and idempotent; the account marker is row-locked and unique, session tombstones use a role-bound HMAC and unique key, and device recaller rotation uses an atomic secret-hash predicate. Existing investor/admin cookie names, session CSRF handling, Sanctum API behavior, portfolio ownership middleware, Kite owner binding, and Google disabled-by-default behavior are preserved.
- Added idempotent `auth:prune-expired-transition-state`, scheduled daily at 03:17 Asia/Kolkata using the existing Laravel scheduler and overlap protection. It prunes expired generation records after lease plus grace, expired device tokens, and 401-day session tombstones. No live scheduler, production database/configuration, provider, or deployment was touched.
- Added synthetic backend regressions for legacy session and recaller replay after migration/logout, versioned-login migration, duplicate migration delivery, one-use device recaller rotation, session-linked device revocation, and another active device session. Added a real-cookie Playwright journey that replays a captured legacy session cookie after migration and checks the independent other-device session. Updated the frontend logout regression to assert the signed transition lease fields travel with logout.

### Verification and impact

- Focused synthetic PHPUnit: **71 passed / 442 assertions** across auth context, CSRF/login, session, portfolio ownership, Google fake-provider, and Kite callback suites using the pre-existing disposable SQLite configuration and fake application key. No provider was called or dependency installed.
- `php scripts/verify-migration-portability.php`: **210 migrations passed**. Focused Vitest: **2 files / 11 tests passed**. `npm run typecheck` passed. `npm run docs:static:check` passed (**54 topics**). `git diff --check` passed.
- `node --check tests/e2e/auth-context-live.spec.js` passed; Playwright `--list` parsed all **6** journeys including captured legacy-cookie replay. `php artisan schedule:list` confirmed the daily cleanup task is registered; a backend regression ran the cleanup command against expired synthetic records. Browser execution remains reserved for the supervisor's pinned host harness.
- Existing headerless clients keep request and cookie names. Account-wide legacy remember cookies are intentionally retired once per account; only remembered devices relying on those old credentials reauthenticate. Independent active session rows are preserved except the exact migrating/logout browser session. A rollback build rejects pre-migration copied recallers because the DB token was rotated; upgraded code also rejects legacy recallers for marked accounts. New per-device recallers are not understood by old builds, so a rollback can require remembered-device sign-in.
- The candidate remains isolated and unreleased. No push, merge, deployment, production migration, real account, secret, provider call, trade, dependency installation, Git metadata write, or other worktree change occurred. Google remains disabled.

### ACTION REQUIRED FROM YOU

- Supervisor: review the updated code and run the pinned independent browser harness against the exact candidate, including the new captured-cookie replay journey. This checkout does not claim host browser acceptance.
- Owner action: **None**; the one-time retirement policy was explicitly approved in comment 7235953568.
- Hosted MySQL backend CI and the repository's required combined acceptance gates remain release prerequisites; neither was run from this isolated task.

## Revocation harness correction and final local audit — 2026-11-28

The independent host browser run on the 1348 worker candidate completed **5/6** journeys. The sole failure was `revokedRememberProbe`: expected 401, received 200. This was an obsolete fixture operation, not evidence that per-device revocation failed: `authFixture.php revoke-remember` only rotated the shared `portfolio_users.remember_token`, while the exercised login issued a `d1` credential in `auth_remember_credentials`. That account-token change does not revoke a device credential and is not the supported revocation contract.

Corrected the disposable fixture to call the production `SessionManagementService::destroySession` for the renewed browser session. The journey still clears every session alias and retains the exact 401 plus `user:null` assertions, so the only remaining authentication path is the rotated device recaller; revoking its session must revoke that credential. It continues to check the protected route rejects access and investor B remains live. The fixture refuses non-synthetic identities and malformed session IDs. Independent browser execution remains under supervisor control and has not been repeated from this checkout.

Local final audit evidence: focused installed SQLite PHPUnit suites passed **64 tests / 417 assertions**, including retirement/replay, other-device session survival, role and headerless behavior, device-secret rotation/revocation, transition supersession/expiry, cleanup, and fake-only Google coverage. Migration portability passed for **210 migrations**. No provider request or install was made. Exact-host browser retest and hosted MySQL CI remain open. Requested master commit `78479bc6` is not present in this checkout's local Git object database or refs, so its auth-integration conflict review could not be completed here; supervisor should compare it when available. No Git metadata or other worktree was modified.

### ACTION REQUIRED FROM YOU

- Supervisor: rerun the pinned independent browser harness on this exact candidate to verify the corrected production-service revocation fixture and all six journeys.
- Supervisor: compare against master change `78479bc6` when its commit is available locally and complete hosted MySQL backend CI before release.
- Owner action: **None**; the one-time staged retirement remains covered by approval 7235953568.

## Final pre-release candidate review — 2026-11-28

The candidate includes the frozen requirements at `docs/specs/authentication-upgrade-v1.md` (commit `e9a44058dc3a9991fb021a3589642c727b983305`) and the approved one-time staged legacy remember-cookie retirement policy above. Review confirmed that versioned login/logout rotates the account-wide legacy remember token once, retires the presented canonical session, and leaves other active session rows intact; device remember credentials are role/session bound and rotated atomically. The rollback limitation is intentional: older binaries do not understand new `d1` per-device recallers, so affected remembered devices may sign in again; migrations/data must be retained. Headerless clients retain canonical session behavior and the legacy guest probe response. Google remains disabled by default.

The existing `UserInviteTest::test_login_with_pending_invite_does_not_disclose_token_or_authenticate` retained its strict `401` assertion but now supplies a valid current selector. This makes the test exercise the modern strict guest-probe contract; headerless native guest behavior remains separately covered as `200 {"user":null}`. No auth assertions were removed or relaxed.

Local verification on the final candidate:

- Focused PHPUnit: **84 passed / 536 assertions** across auth context/session, CSRF/login, portfolio middleware, Google identity/verifier/CSRF fake-provider coverage, invite, and telemetry tests. Synthetic app key; no provider calls.
- Focused Vitest: **4 files / 14 tests passed**; `npm run typecheck` passed.
- Migration portability: **210 migrations passed**.
- Static documentation contract: **54 topics current**; generated OpenAPI check: **255 operations current**.
- `git diff --check`: passed.
- Supervisor independently reports **6/6** real-cookie browser journeys on the prior candidate. This local worker did not rerun them; that result is prior-candidate evidence, not a local run.
- MySQL CI parity was not run. `mysql`/`mariadb` clients and PDO MySQL are installed, but no local MySQL server responds on its socket and no isolated disposable server/database is provisioned. The shared verifier backend path invokes `migrate:fresh`; it must not be pointed at an unverified shared or production database. No Docker container, service, credentials, config, or other shared resource was created or changed. Exact blocker: unavailable isolated MySQL service/database for destructive backend verifier. Required next path: hosted PR CI's ephemeral MySQL 8.4 service and required backend job, followed by supervisor's exact-candidate browser check.
- A broad `npm run test:js` invocation was interrupted after its unrelated Node test runner stalled; it is not claimed as a pass. The targeted Vitest command above completed successfully.

The verification worker made no production or remote changes. Google/provider, account, broker, and trading operations were not used. Local candidate HEAD remains `a4501668be055bdaee4f5673421071125e0f0873`; this worker could not create a review commit because the shared `.git` metadata is read-only (`index.lock`: Read-only file system). The scoped authentication/Google candidate therefore remains uncommitted in the working tree. No push, PR, merge, deployment, or branch mutation was performed.
