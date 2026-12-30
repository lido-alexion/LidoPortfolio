# Issue #509 approved correction — implementation review

Authority: owner acceptance criteria copied into the implementation task from issue #509, comment 8208509908. Starting branch: `codex/issue-509-approved-correction-20261230`. The orchestrator verified/fetched master at `16166890a84284ce34d327a0e9e8154b5576908d`; this sandbox did not fetch again.

## Scope and commits

- Complete revert: `3c369a59904c2ea71b56419c3c769511a4f00ddf`. Its tree is identical to the parent of PR #512's squash commit.
- Initial replacement: `70ed46ab2d2886105f8d4071af039a17f3ac89b6`. Independent review identified an incorrect enrollment-based exclusion of recorded NSE venues in that commit. The follow-up removes that exclusion and deduplicates request-local ledger reads/replay; its hash is supplied in the implementation handoff.
- This implementation agent performed no push, PR creation, independent review, merge, deployment, production change, issue closure, message to another person, or change to another worktree. Independent-review findings were supplied by the orchestrator.

The full net change against the verified master includes the complete requested reversal of all 58 PR #512 files. The replacement was also inspected against the pre-#512 tree. No extra venue-confirmation checkbox, subheader, Cancel Sell button, alternate Holdings view, local shell, finish/resume flow, background suspension, telemetry suppression, global GET middleware, or new saving restriction remains. The initial scope review missed the enrollment-based exclusion subsequently identified by independent review. That exclusion is now removed; the follow-up adds no new policy or scope. Project-wide GET cleanup remains #511.

## Implementation evidence

| Acceptance | Implementation and verification |
| --- | --- |
| Existing Holdings → Add Transaction | Existing navigation/form retained; stock, owner, quantity, latest price, and editable execution venue are passed as form state. Real Holdings and Transactions components are rendered together in the new frontend tests. |
| No writes before Save | Removed write-side recalculation from the two existing GET handlers. A SQL listener asserts zero mutating SQL over repeated Holdings reads, Transactions, Settings, execution mode/state, protections, broker status, and notification-center GETs in an authenticated established portfolio. Frontend tests assert no POST/PUT/DELETE while opening and returning. |
| Open purchases and allocation | Complete ordered stock/profile ledger, no paginated purchase approximation. Uses existing owner partitioning and stock-wide FIFO realization order only for read-only venue evidence. Fully closed episodes are discarded. Fully consumed and partially consumed purchases, sibling owners, foreign portfolios, and quantity mismatches are tested. |
| Incomplete evidence | Unknown on unresolved ownership, conflicting owner/FIFO allocation, missing/invalid venue, synthetic corporate-action shares, unmatched quantity, or absent purchases. Recorded valid NSE/BSE purchase venues are used regardless of enrollment or date. Fee enrollment is not venue evidence. This adds no provenance schema or historical correction. |
| Latest price | Latest stored stock close, falling back to stock metrics; no buy-price fallback. A price preceding the purchase is still available stock-price evidence. Missing, zero, negative, nonnumeric, and infinite prices leave the form empty. |
| Mixed venues | Warning icon/text below toggles and empty quantity; manual quantity and venue can then be saved. |
| Unknown venue | Advisory only, default NSE permitted, interaction even with the current venue clears it, and saving while the advisory remains is tested. |
| Exchange control | BSE sets BSE; NSE+ resets NSE. The existing BSE-only stock restriction remains effective on Save. Dual-listing metadata survives prefill. |
| Normal saving and financial behavior | API test navigates, saves a sale on a different venue, and verifies remaining holdings, realized P/L, grouped DP fee, and cash ledger balance. Existing write, attribution, fee, reconciliation, idempotency and ownership tests remain in the relevant regression selection. |

Existing ownership-presentation tests retain their assertions. Their fixture now performs write-side holding recalculation during setup after inserting raw transaction models; GET is no longer the fixture's materialization step. The navigation-state expectation was extended with the new prefill fields, without removing its ownership guards.

## Initial replacement validation

Dependencies were installed from local caches using the lockfiles; no model/provider substitution was made. PHP tests used `LIDO_ENV_PATH=/tmp/issue509-testing.env`, `APP_ENV=testing`, in-memory SQLite, array cache/session, and `OTEL_SDK_DISABLED=true`. This is offline evidence, not MySQL CI parity.

- Final relevant backend selection: **164 passed, 1 skipped, 1,052 assertions** (165 total). The skip is the existing concurrent same-key MySQL row-lock test.
- Frontend selection: **56 passed** across `holding-sell-preparation`, `sell-attribution`, `transactions-portfolio-ownership`, `holdings-portfolio-ownership`, `transaction-save-recovery`, and `transaction-request-identity`.
- After restoring the replacement controllers, all 7 new backend navigation/venue/save tests passed again (46 assertions).
- `npm run typecheck`: passed.
- `npm run docs:static:check`: passed; transaction docs and assistant corpus regenerated. Unrelated generated timestamp-only files were restored.
- `php artisan openapi:v1 --check`: passed, 255 operations; no `/api/v1` route/schema changed.
- PHP formatting of new service/test and Holdings controller, and `git diff --check`: passed.
- Broader exploratory SQLite filter: 301 passed, 5 errors, 1 skipped, 3 risky (307 total, before the final additional closed-episode test). It also selected unrelated tests by method name. Errors: OPS001 bootstrap cursor null; two V7 bootstrap JSON_LENGTH queries unsupported on SQLite; V9 log-triage missing cache table; Watchlist dispatcher expectation. All five errors and three risky results reproduced with both original pre-replacement controllers temporarily restored in this same worktree; replacement contents were restored afterward. No unrelated fixes or test weakening were made. The new navigation tests fail against those old controllers as expected.

Final backend selection command (from repository root):

```bash
OTEL_SDK_DISABLED=true LIDO_ENV_PATH=/tmp/issue509-testing.env app/vendor/bin/phpunit -c app/phpunit.xml --filter '(HoldingSellPreparationTest|HoldingsOwnershipPresentationTest|HoldingsCalculationServiceTest|HoldingPresentationServiceTest|HoldingsDeletionDryRunTest|HoldingAdoptionTest|HoldingOwnershipBackfillTest|TransactionIndexScopeTest|TransactionSellRealizationTest|TransactionRealizationServiceTest|TransactionUpdateTest|TransactionStockResolverTest|TransactionIdempotencyConcurrencyTest|ExecutionVenueDpFeeLifecycleTest|FeeCalculatorServiceTest|V4Spec005SellAttributionTest|Str16SiblingSellIsolationTest|V5PortfolioReconciliationFoundationTest|SourceCashReconciliationServiceTest|BseIdentityReconciliationTest|BseIdentityReconciliationPlanTest|V5CashStatementTest|BulkTransactionImportTest)::'
```

## Independent-review correction and performance assessment

The prior use of `dp_policy_enrolled` to discard stored NSE was incorrect and has been removed. Both recorded valid venues are authoritative purchase evidence for this advisory, independent of enrollment and purchase date. Missing/invalid venues, insufficient quantity/owner/allocation evidence, and synthetic non-purchase shares retain their existing unknown behavior. The correction does not claim that a purchase venue establishes the eventual sale venue.

Inspection confirmed a repeated full-ledger read and replay for every sibling owner holding of a stock. This scales with owner count and ledger length and is avoidable within the Sell evidence computation. `forHoldings` groups by stock and portfolio, reads/eager-loads the ledger and replays it once per group, and preserves each holding's result key and quantity/owner checks. No pagination, global cache, database writes, or changes to financial allocation were introduced. For five sibling holdings plus one foreign-portfolio holding of the same stock, the regression asserts **two transaction-ledger SELECTs rather than six**. It checks owner/portfolio separation and then adds a purchase and repeats the call to prove fresh evidence is read. This is a deterministic query-count bound, not a production latency benchmark.

Tests now cover NSE and BSE across both enrollment values and dates before/after venue introduction, retain split/bonus unknown evidence, and run existing remaining-purchase and partial-sale cases with unenrolled fixture rows. The authenticated GET SQL-write assertion and normal saving/fee tests remain unchanged.

Follow-up checks:

- Same relevant backend selection above: **166 passed, 1 skipped, 1,068 assertions** (167 total). Only the existing MySQL concurrency test was skipped.
- After removing the unnecessary enrollment flag from the shared raw-transaction fixture, `HoldingSellPreparationTest` passed again: **8 tests, 47 assertions**.
- Same six frontend test files above: **56 passed**.
- `npm run typecheck`, `npm run docs:static:check`, focused `pint --test`, and `git diff --check`: passed.
- Reviewed the full follow-up diff: four files only (venue service, Holdings endpoint integration, focused feature tests, and this review). No UI, financial write, deployment, migration, or project-wide GET changes.

Existing sandbox limitations on production build, browser listening, and MySQL CI remain; none are bypassed. No additional network/build/browser attempts were made for this backend-only correction.

## Limitations and risks

- Production build is blocked by `laravel:fonts`: DNS resolution of `fonts.bunny.net` returns `EAI_AGAIN`. No font/build contract was changed to bypass this.
- Playwright is blocked before tests: sandbox denies Vite listening on `127.0.0.1:4177` with `EPERM`. No browser acceptance pass is claimed.
- Full shared CI parity was not run: the sandbox is offline and no isolated MySQL test database was configured. SQLite runs do not replace the required MySQL, Chromium, or hosted checks.
- Normal financial write paths already maintain holdings. GET now trusts that materialized state and does not silently repair historical/inconsistent rows. Any production repair requires separately approved work; none was performed.
- Existing stock-wide FIFO can conflict with owner attribution. The safe result is an advisory, not a new allocation/accounting policy. A recorded valid NSE/BSE purchase venue is not discarded because of fee enrollment or date. Historical repair is outside this change.
- Venue evidence now reads and replays the complete ledger once per distinct stock/profile in the Holdings response. Siblings share that request-local result. Other pre-existing presentation queries are unchanged; this is not a project-wide performance cleanup. No cross-request cache or new data writes were introduced.
- No global shell/onboarding lifecycle was redesigned. Navigation tests exercise an authenticated existing portfolio and normal mounted navigation; they are not proof that every unrelated application GET is read-only.

## ACTION REQUIRED FROM YOU

Owner scope approval: **None** for this implementation. Orchestrator: repeat fetch/divergence verification, perform independent review, and run required MySQL/frontend/build/browser checks in a network-enabled environment with permitted loopback listening before PR/merge decisions. Resolve or triage the recorded broader-suite failures through that verification. PR creation, merge, deployment, and live acceptance remain exclusively with the orchestrator. Any proposed production repair, new allocation policy, provenance migration, or project-wide GET change requires explicit owner scope approval.
