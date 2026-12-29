# #509 / PR #512 — hosted frontend regression follow-up

Local-only continuation of `99f0dfc4`. No fetch, push, GitHub, Lido, production,
existing database, or deployment access. The existing branch/PR and all prior
untracked handoffs are preserved. Hosted run 52567331616's backend pass and
frontend 45-minute timeout (526 passed, 57 skipped, nine failures) are supplied
owner evidence; this session did not retrieve the run or its traces.

## Findings and correction

The candidate subscribed `LiveHoldingsPage` to every API request's global
counter. Each zero/nonzero transition rebuilt all column cell functions. TanStack
renders these as React component types, so an AI insight request unmounted its
own owning cell and panel. This explains the common Holdings entry point in the
seven AI-08/embedded-AI failures, including lost cached insight, refresh and
copy-prompt recovery. The same rebuild could close an open position menu or
lose focus during unrelated requests.

The counter also disabled both halves of the Sell split button. A deliberately
pending previous-portfolio protections GET therefore disabled the active
portfolio's position menu, even after its own data had loaded. It also blocked
Sell, exact-retry entry and browser history return behind unrelated reads.

The request subscription now lives inside a stable Holdings Sell control. Only
the primary Sell action waits for pending writes/session transitions; other
position actions retain their existing ownership and confirmation guards.
Earlier ordinary Axios GETs may complete independently. Sell synchronously
pauses new GET dispatch, and late read failures still cannot start automatic
CSRF/portfolio recovery while Sell is open. Application diagnostic reports remain
bounded, deferred until Finish, and fail open. The session-transition fetch guard,
explicit recovery, exchange confirmation, transaction payload/key and financial
writer are unchanged. No backend, migration or frozen specification was edited.

## Regression coverage

- Both original AI browser files remain unchanged. The ownership browser test
  retains every assertion and additionally requires Sell to be enabled while
  the previous portfolio read is unresolved.
- A real-table component test checks that the same AI panel and menu DOM nodes
  survive request start/completion, with the primary button guarded and the menu
  available. Prior route tests mocked table rendering and could not see remounts.
- Real Axios adapter tests hold a GET across Sell entry, then complete it with
  200/401/419/404/500. They assert immediate entry, blocked new reads, no automatic
  CSRF GET/retry or report dispatch during Sell, and deferred reporting on Finish.
- Mobile/desktop browser cases hold notification reads across initial Sell,
  verify stock/quantity/price/venue, advance polling, release the read and retain
  zero new requests and zero submissions. Exact-retry/history cases now require
  availability during a held ordinary read and no navigation requests.
- The former unit admission test now holds a real POST instead of a GET, retaining
  all disabled/re-entry and exact retry assertions. Late-error reporting tests
  likewise require admission while retaining all deferred-report assertions. Existing browser pending-write
  and lost-response tests remain. This corrects the obsolete global-read-wait
  expectation; no exchange, auth, diagnostic or financial assertions were relaxed.

## Local evidence

Logs are in `/tmp/issue509-*`; runtime output is not committed.

- Baseline source substitution of `HEAD` Holdings/API into the new regression
  tests: **six failed / six passed** (`before-regression.log`). Sources were
  restored in `finally`. With the fix: **12 passed** (`stability.log`). This is
  component/API reproduction, not a browser claim.
- Focused route tests: **22 passed** (`regression-focused.log`). Final combined
  stability, route, diagnostic and stale-auth rerun: **52 passed / four files**,
  no unhandled errors (`final-focused.log`).
- Production Vite build to `/tmp/issue509-regressions-build`, TypeScript and
  static docs/assistant corpus checks passed. Existing bundle-size/dynamic-import
  warnings remain.
- Focused Node contracts: **four files passed** (auth redirect/session context,
  exchange display, transaction CSV).
- Broad Node suite was interrupted after it stalled beyond its early files;
  authenticated smoke subprocess configuration checks also failed (empty stdout
  instead of their expected marker). Direct invocation with explicitly empty
  configuration prints the expected marker. The underlying subprocess harness
  cause is unresolved; neither the harness nor its assertions was changed.
- Browser collection: **37 tests / four files**. Execution blocked before any
  test by local server startup. Direct Vite confirms `listen EPERM` for
  `127.0.0.1:4177` (`server-bind.log`). No browser pass is claimed.

The full Vitest attempt completed **777 passed / seven failed / 113 files**,
with three unhandled rejections (`regressions-vitest.log`). Six failures and all
three rejections came from the obsolete read-admission assertion and its leaked
entry latch in the stale-auth test file. That test now admits the read, retains
all diagnostic assertions, and cleans up its draft; all 18 tests in that file
pass in the final 52-test rerun. The seventh failure is the unchanged XHR/OTLP
integration test: `listen EPERM` on `127.0.0.1:43127`. The full suite is **not**
claimed green. These checks do not replace the canonical frontend gate or prove
SQL persistence. Prior backend
and database evidence is described in README.md; no new database run occurred.

## Host browser commands for coordinator

Use stable source with no concurrent edits and a fresh local Vite process. These
four suites use synthetic API routes; do not set a production base URL. The
Playwright dependency/browser should already match the lockfile. If the pinned
Chromium is missing, provision it on the host through the normal verifier.

```bash
cd /home/nitty/stox-batch-20261229/sell-readonly-scoped/app
unset STOX_PRODUCTION_BASE_URL STOX_E2E_BASE_URL
CI=1 ./node_modules/.bin/playwright test \
  tests/e2e/ai08-embedded-prompt-recovery.spec.js \
  tests/e2e/embedded-ai.spec.js \
  tests/e2e/holdings-portfolio-ownership.spec.js \
  tests/e2e/local-sell-navigation.spec.js \
  --config tests/e2e/playwright.config.js --project=chromium \
  --workers=1 --retries=0 --trace=on --reporter=list \
  --output=/tmp/issue509-ci-regression-host-results \
  > /tmp/issue509-ci-regression-host.log 2>&1
```

Require all **37** cases to pass without increasing timeouts or excluding cases.
Keep traces/screenshots local. Also run `./node_modules/.bin/vitest run tests/js/tos/otelBrowserXhr.test.jsx`
from `app`: its real XHR/OTLP server needs host port 43127. Then run the complete
frontend parity verifier on
an appropriate host (`./scripts/verify-ci.sh --frontend` from repository root).
Do not publish or contact production as part of this handoff. The prior failing
candidate is `99f0dfc4` if a coordinator needs a separate baseline reproduction;
do not reset this worktree or overwrite its unrelated handoffs.

## ACTION REQUIRED FROM YOU

Coordinator: execute the host browser commands and return the results/traces;
the sandbox cannot bind the test server. Full frontend acceptance remains blocked
until that run and the complete frontend gate pass. No owner approval is needed
for the local fix. Publication stays on HOLD; #509/PR #512 are not closed.
