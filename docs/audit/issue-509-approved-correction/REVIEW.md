# Issue #509 approved correction — implementation review

Authority: owner acceptance criteria copied into the implementation task from issue #509, comment 8208509908. Starting branch: `codex/issue-509-approved-correction-20261230`. The orchestrator verified/fetched master at `16166890a84284ce34d327a0e9e8154b5576908d`; this sandbox did not fetch again.

## Scope and commits

- Complete revert: `3c369a59904c2ea71b56419c3c769511a4f00ddf`. Its tree is identical to the parent of PR #512's squash commit.
- The subsequent replacement commit contains only the changes described below, associated tests, generated transaction documentation, and this review. Its hash is supplied in the implementation handoff.
- No push, PR creation, independent review, merge, deployment, production change, issue closure, message to another person, or change to another worktree was performed.

The full net change against the verified master includes the complete requested reversal of all 58 PR #512 files. The replacement was also inspected against the pre-#512 tree. No extra venue-confirmation checkbox, subheader, Cancel Sell button, alternate Holdings view, local shell, finish/resume flow, background suspension, telemetry suppression, global GET middleware, or new saving restriction remains. No out-of-scope implementation changes were identified. Project-wide GET cleanup remains #511.

## Implementation evidence

| Acceptance | Implementation and verification |
| --- | --- |
| Existing Holdings → Add Transaction | Existing navigation/form retained; stock, owner, quantity, latest price, and editable execution venue are passed as form state. Real Holdings and Transactions components are rendered together in the new frontend tests. |
| No writes before Save | Removed write-side recalculation from the two existing GET handlers. A SQL listener asserts zero mutating SQL over repeated Holdings reads, Transactions, Settings, execution mode/state, protections, broker status, and notification-center GETs in an authenticated established portfolio. Frontend tests assert no POST/PUT/DELETE while opening and returning. |
| Open purchases and allocation | Complete ordered stock/profile ledger, no paginated purchase approximation. Uses existing owner partitioning and stock-wide FIFO realization order only for read-only venue evidence. Fully closed episodes are discarded. Fully consumed and partially consumed purchases, sibling owners, foreign portfolios, and quantity mismatches are tested. |
| Incomplete evidence | Unknown on unresolved ownership, conflicting owner/FIFO allocation, missing/invalid venue, synthetic corporate-action shares, unmatched quantity, or absent purchases. Migration-default NSE is not treated as evidence on legacy unenrolled rows; BSE was never the migration default. This adds no provenance schema or historical correction. |
| Latest price | Latest stored stock close, falling back to stock metrics; no buy-price fallback. A price preceding the purchase is still available stock-price evidence. Missing, zero, negative, nonnumeric, and infinite prices leave the form empty. |
| Mixed venues | Warning icon/text below toggles and empty quantity; manual quantity and venue can then be saved. |
| Unknown venue | Advisory only, default NSE permitted, interaction even with the current venue clears it, and saving while the advisory remains is tested. |
| Exchange control | BSE sets BSE; NSE+ resets NSE. The existing BSE-only stock restriction remains effective on Save. Dual-listing metadata survives prefill. |
| Normal saving and financial behavior | API test navigates, saves a sale on a different venue, and verifies remaining holdings, realized P/L, grouped DP fee, and cash ledger balance. Existing write, attribution, fee, reconciliation, idempotency and ownership tests remain in the relevant regression selection. |

Existing ownership-presentation tests retain their assertions. Their fixture now performs write-side holding recalculation during setup after inserting raw transaction models; GET is no longer the fixture's materialization step. The navigation-state expectation was extended with the new prefill fields, without removing its ownership guards.

## Validation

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

## Limitations and risks

- Production build is blocked by `laravel:fonts`: DNS resolution of `fonts.bunny.net` returns `EAI_AGAIN`. No font/build contract was changed to bypass this.
- Playwright is blocked before tests: sandbox denies Vite listening on `127.0.0.1:4177` with `EPERM`. No browser acceptance pass is claimed.
- Full shared CI parity was not run: the sandbox is offline and no isolated MySQL test database was configured. SQLite runs do not replace the required MySQL, Chromium, or hosted checks.
- Normal financial write paths already maintain holdings. GET now trusts that materialized state and does not silently repair historical/inconsistent rows. Any production repair requires separately approved work; none was performed.
- Existing stock-wide FIFO can conflict with owner attribution. The safe result is an advisory, not a new allocation/accounting policy. Legacy NSE rows without reliable provenance likewise remain advisory; this may produce more unknown venues than users expect. Additional provenance or historical repair is outside this change.
- The evidence query reads the full ledger per holding; sibling holding rows may repeat the same stock query. Correctness is prioritized over pagination, with no new cache writes.
- No global shell/onboarding lifecycle was redesigned. Navigation tests exercise an authenticated existing portfolio and normal mounted navigation; they are not proof that every unrelated application GET is read-only.

## ACTION REQUIRED FROM YOU

Owner scope approval: **None** for this implementation. Orchestrator: repeat fetch/divergence verification, perform independent review, and run required MySQL/frontend/build/browser checks in a network-enabled environment with permitted loopback listening before PR/merge decisions. Resolve or triage the recorded broader-suite failures through that verification. PR creation, merge, deployment, and live acceptance remain exclusively with the orchestrator. Any proposed production repair, new allocation policy, provenance migration, or project-wide GET change requires explicit owner scope approval.
